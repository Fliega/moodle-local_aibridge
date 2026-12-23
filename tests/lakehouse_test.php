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

namespace local_aibridge;

use local_aibridge\lakehouse\archive_store;
use local_aibridge\lakehouse\logstore_compactor;
use local_aibridge\lakehouse\parquet_writer;

/**
 * Parquet writing, log archiving and purging.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\lakehouse\parquet_writer
 * @covers     \local_aibridge\lakehouse\logstore_compactor
 * @covers     \local_aibridge\lakehouse\archive_store
 */
final class lakehouse_test extends \advanced_testcase {
    /**
     * The file has the Parquet magic at both ends and a footer of the stated length.
     */
    public function test_parquet_layout(): void {
        $path = make_request_directory() . '/t.parquet';
        $stream = fopen($path, 'wb');
        $writer = new parquet_writer($stream, ['id' => ['type' => parquet_writer::INT64],
            'name' => ['type' => parquet_writer::STRING, 'optional' => true]], parquet_writer::CODEC_GZIP, 2);
        $writer->add_rows([['id' => 1, 'name' => 'Lena'], ['id' => 2, 'name' => null], ['id' => 3, 'name' => 'Jörg']]);
        $size = $writer->close();
        fclose($stream);
        $bytes = file_get_contents($path);
        $this->assertSame($size, strlen($bytes));
        $this->assertSame('PAR1', substr($bytes, 0, 4));
        $this->assertSame('PAR1', substr($bytes, -4));
        $footer = unpack('V', substr($bytes, -8, 4))[1];
        $this->assertLessThan($size, $footer + 12);
        $this->assertStringContainsString('local_aibridge parquet_writer', substr($bytes, -8 - $footer, $footer));
    }

    /**
     * Old log days are archived with pseudonyms, recorded, logged and purged when asked.
     */
    public function test_archive_and_purge(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('exportenabled', 1, 'local_aibridge');
        set_config('purgelogstore', 1, 'local_aibridge');
        set_config('colddays', 30, 'local_aibridge');
        $DB->delete_records('logstore_standard_log');
        $old = time() - 100 * DAYSECS;
        $base = ['eventname' => '\\core\\event\\course_viewed', 'component' => 'core', 'action' => 'viewed', 'target' => 'course',
            'objecttable' => null, 'objectid' => null, 'crud' => 'r', 'edulevel' => 2, 'contextid' => 1, 'contextlevel' => 50,
            'contextinstanceid' => 2, 'userid' => 5, 'courseid' => 2, 'relateduserid' => null, 'anonymous' => 0,
            'other' => json_encode(['query' => 'private search', 'count' => 3]), 'timecreated' => $old, 'origin' => 'web',
            'ip' => '10.1.2.3', 'realuserid' => null];
        $DB->insert_records('logstore_standard_log', [$base, array_merge($base, ['userid' => 6]),
            array_merge($base, ['timecreated' => time()])]);
        $sink = $this->redirectEvents();
        $this->expectOutputRegex('/archived 2 log rows/');
        $stats = logstore_compactor::run();
        $this->assertSame(1, $stats['days']);
        $this->assertSame(2, $stats['rows']);
        $this->assertSame(2, $stats['purged']);
        $this->assertSame(1, $DB->count_records('logstore_standard_log'));
        $archive = $DB->get_record('local_aibridge_archives', []);
        $file = archive_store::local_path($archive->location);
        $this->assertNotNull($file);
        $this->assertSame($archive->sha256, hash_file('sha256', $file));
        $content = $this->unpack(file_get_contents($file));
        $this->assertStringNotContainsString('10.1.2.3', $content);
        $this->assertStringNotContainsString('private search', $content);
        $this->assertStringContainsString(local\pseudonym::of(5), $content);
        $names = array_map(static fn($e) => $e->eventname, $sink->get_events());
        $this->assertContains('\\local_aibridge\\event\\archive_created', $names);
        $this->assertContains('\\local_aibridge\\event\\logstore_purged', $names);
        // Nothing left to do on the next run.
        $this->assertSame(0, logstore_compactor::run()['days']);
    }

    /**
     * Keys cannot leave the archive folder.
     */
    public function test_key_validation(): void {
        $this->expectException(\coding_exception::class);
        archive_store::local_path('../../config.php');
    }

    /**
     * Content of a Parquet file with its compressed pages unpacked.
     *
     * @param string $raw
     * @return string
     */
    private function unpack(string $raw): string {
        $text = $raw;
        $pos = 0;
        while (($pos = strpos($raw, "\x1f\x8b\x08", $pos)) !== false) {
            $text .= inflate_add(inflate_init(ZLIB_ENCODING_GZIP), substr($raw, $pos), ZLIB_SYNC_FLUSH);
            $pos += 3;
        }
        return $text;
    }
}
