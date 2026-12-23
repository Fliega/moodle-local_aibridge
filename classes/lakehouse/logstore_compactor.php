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

use local_aibridge\local\config;
use local_aibridge\local\pseudonym;

/**
 * Moves old rows of the standard log into pseudonymous Parquet files, one file per day.
 *
 * logstore_standard_log is usually the largest table of a Moodle site. Days older than the cold threshold are
 * written to Parquet (with user ids replaced by pseudonyms, IP addresses and free text left out) and, if the
 * admin chose so, deleted from the database after the file was stored and its checksum recorded.
 *
 * Days are processed oldest first, a few per run, under a lock, so the task never competes with itself and
 * catches up gradually after being switched on.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class logstore_compactor {
    /** @var int Days handled per run. */
    public const DAYS_PER_RUN = 3;

    /** @var int Rows read per query. */
    private const CHUNK = 20000;

    /** @var int Rows deleted per statement when purging. */
    private const DELETE_CHUNK = 10000;

    /**
     * Archive schema.
     *
     * @return array
     */
    public static function schema(): array {
        $w = parquet_writer::class;
        return [
            'id' => ['type' => $w::INT64],
            'eventname' => ['type' => $w::STRING],
            'component' => ['type' => $w::STRING],
            'action' => ['type' => $w::STRING],
            'target' => ['type' => $w::STRING],
            'objecttable' => ['type' => $w::STRING, 'optional' => true],
            'objectid' => ['type' => $w::INT64, 'optional' => true],
            'crud' => ['type' => $w::STRING],
            'edulevel' => ['type' => $w::INT64],
            'contextid' => ['type' => $w::INT64],
            'contextlevel' => ['type' => $w::INT64],
            'contextinstanceid' => ['type' => $w::INT64],
            'actor' => ['type' => $w::STRING],
            'courseid' => ['type' => $w::INT64, 'optional' => true],
            'related' => ['type' => $w::STRING, 'optional' => true],
            'anonymous' => ['type' => $w::BOOLEAN],
            'other' => ['type' => $w::STRING, 'optional' => true],
            'timecreated' => ['type' => $w::INT64],
            'origin' => ['type' => $w::STRING, 'optional' => true],
            'realactor' => ['type' => $w::STRING, 'optional' => true],
        ];
    }

    /**
     * One run.
     *
     * @param int|null $now For tests.
     * @return array{days: int, rows: int, purged: int}
     */
    public static function run(?int $now = null): array {
        $stats = ['days' => 0, 'rows' => 0, 'purged' => 0];
        if (!config::bool('exportenabled')) {
            return $stats;
        }
        $now ??= time();
        $lock = \core\lock\lock_config::get_lock_factory('local_aibridge')->get_lock('compactor', 0);
        if (!$lock) {
            mtrace('local_aibridge: compactor already running');
            return $stats;
        }
        try {
            foreach (self::pending_days($now) as $day) {
                $result = self::archive_day($day);
                $stats['days']++;
                $stats['rows'] += $result['rows'];
                $stats['purged'] += $result['purged'];
            }
        } finally {
            $lock->release();
        }
        return $stats;
    }

    /**
     * Days older than the cold threshold that have rows and no archive yet, oldest first.
     *
     * @param int $now
     * @return string[] YYYY-MM-DD in UTC.
     */
    public static function pending_days(int $now): array {
        global $DB;
        $cutoff = intdiv($now - config::int('colddays') * DAYSECS, DAYSECS) * DAYSECS;
        $days = [];
        $done = $DB->get_records_menu('local_aibridge_archives', ['source' => 'logstore'], '', 'partitionday, id');
        // Continue after the newest archived day; rows written into archived days later stay in the log.
        $start = $done ? (int)strtotime(max(array_keys($done)) . ' 00:00:00 UTC') + DAYSECS : 0;
        while (count($days) < self::DAYS_PER_RUN) {
            // Jump straight to the next day that has rows, so gaps of months cost one query.
            $next = (int)$DB->get_field_sql(
                'SELECT MIN(timecreated) FROM {logstore_standard_log} WHERE timecreated >= ?',
                [$start]
            );
            if (!$next || $next >= $cutoff) {
                break;
            }
            $start = intdiv($next, DAYSECS) * DAYSECS;
            $day = gmdate('Y-m-d', $start);
            if (!isset($done[$day])) {
                $days[] = $day;
            }
            $start += DAYSECS;
        }
        return $days;
    }

    /**
     * Archives one day.
     *
     * @param string $day YYYY-MM-DD (UTC).
     * @return array{rows: int, purged: int}
     */
    public static function archive_day(string $day): array {
        global $DB;
        $start = (int)strtotime($day . ' 00:00:00 UTC');
        $end = $start + DAYSECS;
        $tmp = make_request_directory() . '/part.parquet';
        $stream = fopen($tmp, 'wb');
        $writer = new parquet_writer($stream, self::schema());
        $rows = 0;
        $minid = 0;
        $maxid = 0;
        $lastid = 0;
        do {
            $records = $DB->get_records_select(
                'logstore_standard_log',
                'timecreated >= ? AND timecreated < ? AND id > ?',
                [$start, $end, $lastid],
                'id ASC',
                '*',
                0,
                self::CHUNK
            );
            $batch = [];
            foreach ($records as $r) {
                $batch[] = self::row($r);
                $lastid = (int)$r->id;
                $minid = $minid ?: (int)$r->id;
                $maxid = (int)$r->id;
            }
            $writer->add_rows($batch);
            $rows += count($batch);
        } while (count($records) === self::CHUNK);
        $bytes = $writer->close();
        fclose($stream);
        if (!$rows) {
            return ['rows' => 0, 'purged' => 0];
        }
        $sha = hash_file('sha256', $tmp);
        $location = archive_store::put("logstore/day={$day}/part-{$minid}.parquet", $tmp);
        $id = (int)$DB->insert_record('local_aibridge_archives', (object)['partitionday' => $day, 'source' => 'logstore',
            'location' => $location, 'rowcount' => $rows, 'bytes' => $bytes, 'sha256' => $sha, 'minid' => $minid,
            'maxid' => $maxid, 'purged' => 0, 'timecreated' => time()]);
        \local_aibridge\event\archive_created::fire(
            \context_system::instance()->id,
            $id,
            ['rowcount' => $rows, 'partitionday' => $day]
        );
        mtrace("local_aibridge: archived {$rows} log rows of {$day} ({$bytes} bytes)");

        $purged = 0;
        if (config::bool('purgelogstore')) {
            $purged = self::purge($id);
        }
        return ['rows' => $rows, 'purged' => $purged];
    }

    /**
     * Deletes the archived rows of one archive from the standard log.
     *
     * Only rows inside both the id range and the day are deleted, so rows written late into an old day
     * (restores, imports) stay until a later archive covers them.
     *
     * @param int $archiveid
     * @return int Deleted rows.
     */
    public static function purge(int $archiveid): int {
        global $DB;
        $archive = $DB->get_record('local_aibridge_archives', ['id' => $archiveid], '*', MUST_EXIST);
        if ((int)$archive->purged) {
            return 0;
        }
        $local = archive_store::local_path((string)$archive->location);
        if ($local !== null && hash_file('sha256', $local) !== $archive->sha256) {
            throw new \moodle_exception('errorarchivechecksum', 'local_aibridge');
        }
        $start = (int)strtotime($archive->partitionday . ' 00:00:00 UTC');
        $deleted = 0;
        for ($from = (int)$archive->minid; $from <= (int)$archive->maxid; $from += self::DELETE_CHUNK) {
            $params = [$from, min((int)$archive->maxid, $from + self::DELETE_CHUNK - 1), $start, $start + DAYSECS];
            $select = 'id >= ? AND id <= ? AND timecreated >= ? AND timecreated < ?';
            $deleted += $DB->count_records_select('logstore_standard_log', $select, $params);
            $DB->delete_records_select('logstore_standard_log', $select, $params);
        }
        $DB->set_field('local_aibridge_archives', 'purged', 1, ['id' => $archive->id]);
        \local_aibridge\event\logstore_purged::fire(
            \context_system::instance()->id,
            (int)$archive->id,
            ['rowcount' => $deleted, 'partitionday' => $archive->partitionday]
        );
        return $deleted;
    }

    /**
     * One archive row: ids replaced by pseudonyms, IP address dropped, only numbers and flags kept from other.
     *
     * @param \stdClass $r Log record.
     * @return array
     */
    public static function row(\stdClass $r): array {
        $other = null;
        if (!empty($r->other) && $r->other !== 'N;') {
            $decoded = json_decode((string)$r->other, true);
            if (!is_array($decoded)) {
                // Rows written before Moodle stored JSON here. Classes are never loaded.
                // phpcs:ignore moodle.PHP.ForbiddenFunctions.Found
                $decoded = @unserialize((string)$r->other, ['allowed_classes' => false]);
            }
            if (is_array($decoded)) {
                $safe = array_filter($decoded, static fn($v) => is_int($v) || is_float($v) || is_bool($v) ||
                    (is_string($v) && is_numeric($v) && strlen($v) < 20));
                $other = $safe ? json_encode($safe) : null;
            }
        }
        return [
            'id' => (int)$r->id, 'eventname' => (string)$r->eventname, 'component' => (string)$r->component,
            'action' => (string)$r->action, 'target' => (string)$r->target,
            'objecttable' => $r->objecttable !== null && $r->objecttable !== '' ? (string)$r->objecttable : null,
            'objectid' => $r->objectid !== null ? (int)$r->objectid : null, 'crud' => (string)$r->crud,
            'edulevel' => (int)$r->edulevel, 'contextid' => (int)$r->contextid, 'contextlevel' => (int)$r->contextlevel,
            'contextinstanceid' => (int)$r->contextinstanceid, 'actor' => pseudonym::of((int)$r->userid),
            'courseid' => $r->courseid !== null ? (int)$r->courseid : null,
            'related' => $r->relateduserid ? pseudonym::of((int)$r->relateduserid) : null,
            'anonymous' => (bool)$r->anonymous, 'other' => $other, 'timecreated' => (int)$r->timecreated,
            'origin' => $r->origin !== null ? (string)$r->origin : null,
            'realactor' => !empty($r->realuserid) ? pseudonym::of((int)$r->realuserid) : null,
        ];
    }

    /**
     * Deletes archives older than the retention period.
     *
     * @param int $days 0 keeps archives forever.
     * @return int Deleted archives.
     */
    public static function expire(int $days): int {
        global $DB;
        if ($days <= 0) {
            return 0;
        }
        $cutoff = gmdate('Y-m-d', time() - $days * DAYSECS);
        $count = 0;
        foreach ($DB->get_records_select('local_aibridge_archives', 'partitionday < ?', [$cutoff]) as $archive) {
            archive_store::delete((string)$archive->location);
            $DB->delete_records('local_aibridge_archives', ['id' => $archive->id]);
            $count++;
        }
        return $count;
    }
}
