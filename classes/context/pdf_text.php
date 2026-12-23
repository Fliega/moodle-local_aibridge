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

namespace local_aibridge\context;

/**
 * Pulls readable text out of a PDF without external tools.
 *
 * Handles the PDFs course material usually consists of: Flate-compressed content streams, literal and hex
 * strings, the Tj, TJ, ' and " operators, line moves, and ToUnicode maps for fonts with two-byte codes.
 * Scanned PDFs contain no text and give an empty result; the caller says so instead of sending noise.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_text {
    /** @var int Upper limit of decompressed bytes per stream, against decompression bombs. */
    private const MAX_STREAM = 20 * 1024 * 1024;

    /**
     * Text of a PDF.
     *
     * @param string $pdf Raw file content.
     * @return string
     */
    public static function extract(string $pdf): string {
        if (!str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF')) {
            return '';
        }
        $streams = self::streams($pdf);
        $map = [];
        foreach ($streams as $stream) {
            if (str_contains($stream, 'begincmap')) {
                $map += self::cmap($stream);
            }
        }
        $out = [];
        foreach ($streams as $stream) {
            if (str_contains($stream, 'BT') && !str_contains($stream, 'begincmap')) {
                $text = self::text_of($stream, $map);
                if (trim($text) !== '') {
                    $out[] = $text;
                }
            }
        }
        $text = implode("\n", $out);
        $text = preg_replace("/[ \t]+/", ' ', $text);
        return trim(preg_replace("/\n\s*\n+/", "\n\n", $text));
    }

    /**
     * Decoded streams of the file.
     *
     * @param string $pdf
     * @return string[]
     */
    private static function streams(string $pdf): array {
        $out = [];
        if (!preg_match_all('/<<(.*?)>>\s*stream\r?\n/s', $pdf, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        foreach ($matches[0] as $i => $match) {
            $dict = $matches[1][$i][0];
            $start = $match[1] + strlen($match[0]);
            $end = strpos($pdf, 'endstream', $start);
            if ($end === false) {
                continue;
            }
            $data = rtrim(substr($pdf, $start, $end - $start), "\r\n");
            if (preg_match('#/(Subtype\s*/Image|Type\s*/XObject\s*/Subtype\s*/Image)#', $dict)) {
                continue;
            }
            if (str_contains($dict, '/FlateDecode')) {
                $decoded = @gzuncompress($data, self::MAX_STREAM);
                if ($decoded === false) {
                    $decoded = @gzinflate(substr($data, 2), self::MAX_STREAM);
                }
                if ($decoded === false) {
                    continue;
                }
                $data = $decoded;
            } else if (preg_match('#/Filter\s*/(?!FlateDecode)#', $dict)) {
                // DCT, JBIG2 and friends are images; LZW and ASCII85 are rare in text streams.
                continue;
            }
            $out[] = $data;
        }
        return $out;
    }

    /**
     * Code to Unicode map from a ToUnicode CMap.
     *
     * @param string $cmap
     * @return array<string, string> Hex code to UTF-8.
     */
    private static function cmap(string $cmap): array {
        $map = [];
        $utf8 = static fn(string $hex) => \core_text::convert(
            hex2bin(strlen($hex) % 2 ? '0' . $hex : $hex) ?: '',
            'UTF-16BE',
            'UTF-8'
        );
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks)) {
            foreach ($blocks[1] as $block) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs, PREG_SET_ORDER);
                foreach ($pairs as $pair) {
                    $map[strtoupper($pair[1])] = $utf8($pair[2]);
                }
            }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks)) {
            foreach ($blocks[1] as $block) {
                preg_match_all(
                    '/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<([0-9A-Fa-f]+)>|\[([^\]]*)\])/',
                    $block,
                    $ranges,
                    PREG_SET_ORDER
                );
                foreach ($ranges as $range) {
                    $from = hexdec($range[1]);
                    $to = min(hexdec($range[2]), $from + 0xFFFF);
                    $width = strlen($range[1]);
                    if (!empty($range[5])) {
                        preg_match_all('/<([0-9A-Fa-f]+)>/', $range[5], $targets);
                        foreach ($targets[1] as $k => $target) {
                            $map[strtoupper(str_pad(dechex($from + $k), $width, '0', STR_PAD_LEFT))] = $utf8($target);
                        }
                        continue;
                    }
                    $base = hexdec($range[4]);
                    for ($code = $from; $code <= $to; $code++) {
                        $map[strtoupper(str_pad(dechex($code), $width, '0', STR_PAD_LEFT))] =
                            $utf8(str_pad(dechex($base + $code - $from), 4, '0', STR_PAD_LEFT));
                    }
                }
            }
        }
        return $map;
    }

    /**
     * Text shown by one content stream.
     *
     * @param string $stream
     * @param array $map
     * @return string
     */
    private static function text_of(string $stream, array $map): string {
        $out = '';
        preg_match_all('/BT(.*?)ET/s', $stream, $blocks);
        foreach ($blocks[1] as $block) {
            $tokens = '/(\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]*>|\[(?:[^\]\\\\]|\\\\.)*\]|-?\d*\.?\d+|\/\S+|[A-Za-z\'"*]+)/s';
            preg_match_all($tokens, $block, $parts);
            $operands = [];
            foreach ($parts[1] as $token) {
                $first = $token[0];
                if ($first === '(' || $first === '<' || $first === '[' || $first === '/' || is_numeric($token)) {
                    $operands[] = $token;
                    continue;
                }
                switch ($token) {
                    case 'Tj':
                        $out .= self::decode_string((string)end($operands), $map);
                        break;
                    case "'":
                    case '"':
                        $out .= "\n" . self::decode_string((string)end($operands), $map);
                        break;
                    case 'TJ':
                        $array = (string)end($operands);
                        preg_match_all('/\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]*>|-?\d*\.?\d+/s', $array, $items);
                        foreach ($items[0] as $item) {
                            // A large negative kerning value is a word gap in most generators.
                            $out .= is_numeric($item) ? ((float)$item < -200 ? ' ' : '') : self::decode_string($item, $map);
                        }
                        break;
                    case 'Td':
                    case 'TD':
                        $dy = (float)($operands[count($operands) - 1] ?? 0);
                        $out .= $dy != 0 ? "\n" : ' ';
                        break;
                    case 'T*':
                    case 'Tm':
                        $out .= "\n";
                        break;
                }
                $operands = [];
            }
            $out .= "\n";
        }
        return $out;
    }

    /**
     * Decodes a literal or hex string.
     *
     * @param string $token
     * @param array $map
     * @return string
     */
    private static function decode_string(string $token, array $map): string {
        if ($token === '') {
            return '';
        }
        if ($token[0] === '<') {
            $hex = strtoupper(preg_replace('/\s+/', '', trim($token, '<>')));
            if ($map) {
                $out = '';
                $width = isset($map[substr($hex, 0, 4)]) ? 4 : 2;
                for ($i = 0; $i < strlen($hex); $i += $width) {
                    $code = substr($hex, $i, $width);
                    $out .= $map[$code] ?? '';
                }
                return $out;
            }
            return self::latin(hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex) ?: '');
        }
        $body = substr($token, 1, -1);
        $body = preg_replace_callback('/\\\\([nrtbf()\\\\]|[0-7]{1,3}|\r?\n)/', static function ($m) {
            $c = $m[1];
            return match (true) {
                $c === 'n' => "\n", $c === 'r' => "\r", $c === 't' => "\t", $c === 'b', $c === 'f' => '',
                $c === '(', $c === ')', $c === '\\' => $c,
                ctype_digit($c) => chr(octdec($c) & 0xFF),
                default => '',
            };
        }, $body);
        if ($map && preg_match('/[\x00-\x08]/', $body)) {
            return self::decode_string('<' . bin2hex($body) . '>', $map);
        }
        return self::latin($body);
    }

    /**
     * Single-byte PDF text as UTF-8.
     *
     * @param string $bytes
     * @return string
     */
    private static function latin(string $bytes): string {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return \core_text::convert(substr($bytes, 2), 'UTF-16BE', 'UTF-8');
        }
        return preg_match('//u', $bytes) ? $bytes : \core_text::convert($bytes, 'windows-1252', 'UTF-8');
    }
}
