<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace local_aibridge\lakehouse;

/**
 * Writes Apache Parquet files in pure PHP.
 *
 * Supports what log archives need: flat schemas of INT64, DOUBLE, BOOLEAN and UTF-8 strings, required or
 * optional, PLAIN encoding, uncompressed or GZIP pages, several row groups. The file metadata is written with
 * the Thrift compact protocol. Files open in DuckDB, Spark, pandas/pyarrow, Trino and every other Parquet reader.
 *
 * Usage: create with a schema, call {@see self::add_rows()} any number of times, then {@see self::close()}.
 * Rows are buffered per row group and written to the stream, so memory stays bounded by the row group size.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class parquet_writer {
    /** @var string 64-bit integer column. */
    public const INT64 = 'int64';

    /** @var string Double column. */
    public const DOUBLE = 'double';

    /** @var string Boolean column. */
    public const BOOLEAN = 'boolean';

    /** @var string UTF-8 string column. */
    public const STRING = 'string';

    /** @var int No compression. */
    public const CODEC_NONE = 0;

    /** @var int GZIP compression. */
    public const CODEC_GZIP = 2;

    /** @var array Parquet physical types. */
    private const PHYSICAL = [self::BOOLEAN => 0, self::INT64 => 2, self::DOUBLE => 5, self::STRING => 6];

    /** @var resource Output stream. */
    private $stream;

    /** @var int Bytes written so far. */
    private int $offset = 0;

    /** @var array Buffered rows. */
    private array $buffer = [];

    /** @var array Row group metadata. */
    private array $rowgroups = [];

    /** @var int Rows written. */
    private int $rows = 0;

    /**
     * Constructor.
     *
     * @param resource $stream Writable stream, e.g. from fopen($path, 'wb').
     * @param array $schema Column name => ['type' => one of the type constants, 'optional' => bool].
     * @param int $codec {@see self::CODEC_NONE} or {@see self::CODEC_GZIP}.
     * @param int $rowgroupsize Rows per row group.
     */
    public function __construct(
        $stream,
        /** @var array Columns of the file. */
        private array $schema,
        /** @var int Compression. */
        private int $codec = self::CODEC_GZIP,
        /** @var int Rows per row group. */
        private int $rowgroupsize = 50000
    ) {
        foreach ($schema as $name => $column) {
            if (!isset(self::PHYSICAL[$column['type'] ?? '']) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string)$name)) {
                throw new \coding_exception('Invalid Parquet column ' . $name);
            }
        }
        if ($codec === self::CODEC_GZIP && !function_exists('gzencode')) {
            $this->codec = self::CODEC_NONE;
        }
        $this->stream = $stream;
        $this->write('PAR1');
    }

    /**
     * Adds rows.
     *
     * @param array $rows Each an associative array or object with the schema's columns.
     * @return void
     */
    public function add_rows(array $rows): void {
        foreach ($rows as $row) {
            $this->buffer[] = (array)$row;
            if (count($this->buffer) >= $this->rowgroupsize) {
                $this->flush_rowgroup();
            }
        }
    }

    /**
     * Writes the footer. The stream stays open.
     *
     * @return int Total bytes written.
     */
    public function close(): int {
        $this->flush_rowgroup();
        $schema = [self::struct([[4, 'binary', 'schema'], [5, 'i32', count($this->schema)]])];
        foreach ($this->schema as $name => $column) {
            $fields = [[1, 'i32', self::PHYSICAL[$column['type']]], [3, 'i32', empty($column['optional']) ? 0 : 1],
                [4, 'binary', (string)$name]];
            if ($column['type'] === self::STRING) {
                $fields[] = [6, 'i32', 0];
            }
            $schema[] = self::struct($fields);
        }
        $meta = self::struct([
            [1, 'i32', 1],
            [2, 'list', ['struct', $schema]],
            [3, 'i64', $this->rows],
            [4, 'list', ['struct', $this->rowgroups]],
            [6, 'binary', 'local_aibridge parquet_writer'],
        ]);
        $this->write($meta);
        $this->write(pack('V', strlen($meta)));
        $this->write('PAR1');
        return $this->offset;
    }

    /**
     * Writes buffered rows as one row group.
     *
     * @return void
     */
    private function flush_rowgroup(): void {
        if (!$this->buffer) {
            return;
        }
        $count = count($this->buffer);
        $chunks = [];
        $total = 0;
        foreach ($this->schema as $name => $column) {
            $values = array_column($this->buffer, $name);
            if (count($values) !== $count) {
                // The function array_column skips missing keys; fill them as nulls in order.
                $values = array_map(static fn($row) => $row[$name] ?? null, $this->buffer);
            }
            [$chunk, $size] = $this->write_column((string)$name, $column, $values);
            $chunks[] = $chunk;
            $total += $size;
        }
        $this->rowgroups[] = self::struct([[1, 'list', ['struct', $chunks]], [2, 'i64', $total], [3, 'i64', $count]]);
        $this->rows += $count;
        $this->buffer = [];
    }

    /**
     * Writes one column chunk with a single data page.
     *
     * @param string $name
     * @param array $column
     * @param array $values
     * @return array{0: string, 1: int} Encoded ColumnChunk and uncompressed size.
     */
    private function write_column(string $name, array $column, array $values): array {
        $optional = !empty($column['optional']);
        $type = $column['type'];
        $body = '';
        if ($optional) {
            $levels = self::rle_bits(array_map(static fn($v) => $v === null ? 0 : 1, $values));
            $body .= pack('V', strlen($levels)) . $levels;
            $values = array_values(array_filter($values, static fn($v) => $v !== null));
        } else {
            $values = array_map(static fn($v) => $v ?? ($type === self::STRING ? '' : 0), $values);
        }
        $body .= match ($type) {
            self::INT64 => pack('P*', ...array_map('intval', $values)),
            self::DOUBLE => pack('e*', ...array_map('floatval', $values)),
            self::BOOLEAN => self::bitpack(array_map(static fn($v) => $v ? 1 : 0, $values)),
            default => implode('', array_map(static fn($v) => pack('V', strlen((string)$v)) . (string)$v, $values)),
        };
        $compressed = $this->codec === self::CODEC_GZIP ? gzencode($body, 6) : $body;
        $header = self::struct([
            [1, 'i32', 0],
            [2, 'i32', strlen($body)],
            [3, 'i32', strlen($compressed)],
            [5, 'struct', [[1, 'i32', $this->pending_rows()], [2, 'i32', 0], [3, 'i32', 3], [4, 'i32', 3]]],
        ]);
        $pageoffset = $this->offset;
        $this->write($header);
        $this->write($compressed);
        $meta = self::struct([
            [1, 'i32', self::PHYSICAL[$type]],
            [2, 'list', ['i32', [0, 3]]],
            [3, 'list', ['binary', [$name]]],
            [4, 'i32', $this->codec],
            [5, 'i64', $this->pending_rows()],
            [6, 'i64', strlen($header) + strlen($body)],
            [7, 'i64', strlen($header) + strlen($compressed)],
            [9, 'i64', $pageoffset],
        ]);
        return [self::struct([[2, 'i64', $pageoffset], [3, 'struct_raw', $meta]]), strlen($header) + strlen($body)];
    }

    /**
     * Rows in the row group being written.
     *
     * @return int
     */
    private function pending_rows(): int {
        return count($this->buffer);
    }

    /**
     * Bit-packs booleans, least significant bit first.
     *
     * @param int[] $bits
     * @return string
     */
    private static function bitpack(array $bits): string {
        $out = '';
        foreach (array_chunk($bits, 8) as $byte) {
            $value = 0;
            foreach ($byte as $i => $bit) {
                $value |= $bit << $i;
            }
            $out .= chr($value);
        }
        return $out;
    }

    /**
     * RLE encoding of 1-bit definition levels (runs of equal values).
     *
     * @param int[] $bits
     * @return string
     */
    private static function rle_bits(array $bits): string {
        $out = '';
        $count = count($bits);
        for ($i = 0; $i < $count;) {
            $value = $bits[$i];
            $run = 1;
            while ($i + $run < $count && $bits[$i + $run] === $value) {
                $run++;
            }
            $out .= self::varint($run << 1) . chr($value);
            $i += $run;
        }
        return $out;
    }

    /**
     * Unsigned varint.
     *
     * @param int $value
     * @return string
     */
    private static function varint(int $value): string {
        $out = '';
        while (true) {
            if (($value & ~0x7F) === 0) {
                return $out . chr($value);
            }
            $out .= chr(($value & 0x7F) | 0x80);
            $value = ($value >> 7) & (PHP_INT_MAX >> 6);
        }
    }

    /**
     * Zigzag varint of a signed integer.
     *
     * @param int $value
     * @return string
     */
    private static function zigzag(int $value): string {
        return self::varint(($value << 1) ^ ($value >> 63));
    }

    /** @var array Thrift compact type ids. */
    private const TTYPE = ['i32' => 5, 'i64' => 6, 'binary' => 8, 'list' => 9, 'struct' => 12, 'struct_raw' => 12];

    /**
     * Encodes a Thrift struct in the compact protocol.
     *
     * @param array $fields Each [field id, type, value], in increasing id order.
     * @return string
     */
    private static function struct(array $fields): string {
        $out = '';
        $last = 0;
        foreach ($fields as [$id, $type, $value]) {
            $delta = $id - $last;
            $out .= $delta > 0 && $delta <= 15 ? chr(($delta << 4) | self::TTYPE[$type])
                : chr(self::TTYPE[$type]) . self::zigzag($id);
            $last = $id;
            $out .= self::value($type, $value);
        }
        return $out . "\x00";
    }

    /**
     * Encodes a value.
     *
     * @param string $type
     * @param mixed $value
     * @return string
     */
    private static function value(string $type, $value): string {
        switch ($type) {
            case 'i32':
            case 'i64':
                return self::zigzag((int)$value);
            case 'binary':
                return self::varint(strlen((string)$value)) . $value;
            case 'struct':
                return self::struct($value);
            case 'struct_raw':
                return $value;
            case 'list':
                [$elemtype, $items] = $value;
                $size = count($items);
                $header = $size < 15 ? chr(($size << 4) | self::TTYPE[$elemtype])
                    : chr(0xF0 | self::TTYPE[$elemtype]) . self::varint($size);
                $body = '';
                foreach ($items as $item) {
                    // Struct items arrive already encoded.
                    $body .= $elemtype === 'struct' ? $item : self::value($elemtype, $item);
                }
                return $header . $body;
        }
        throw new \coding_exception('Unknown Thrift type ' . $type);
    }

    /**
     * Writes bytes.
     *
     * @param string $bytes
     * @return void
     */
    private function write(string $bytes): void {
        if ($bytes === '') {
            return;
        }
        if (fwrite($this->stream, $bytes) !== strlen($bytes)) {
            throw new \moodle_exception('errorarchivewrite', 'local_aibridge');
        }
        $this->offset += strlen($bytes);
    }
}
