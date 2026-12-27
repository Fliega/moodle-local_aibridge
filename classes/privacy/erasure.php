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

namespace local_aibridge\privacy;

use local_aibridge\local\config;
use local_aibridge\local\pseudonym;

/**
 * Erases a person from CoursePulse, everywhere it holds data (GDPR art. 17, Swiss FADP art. 32).
 *
 * Moodle tables are cleaned at once. External stores and Kafka consumers learn about it through a tombstone:
 * an outbox row that the dispatcher turns into a compacted Kafka tombstone or, in direct mode, into an erase
 * call on the storage driver. Parquet archives of the standard log hold pseudonyms only, never names or ids,
 * and are deleted when they reach the archive retention period.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class erasure {
    /**
     * Erases a user.
     *
     * @param int $userid
     * @return int Rows removed from Moodle tables.
     */
    public static function erase_user(int $userid): int {
        global $DB;
        if ($userid <= 0) {
            return 0;
        }
        $rows = 0;
        $rows += $DB->count_records('local_aibridge_metrics', ['userid' => $userid]);
        $DB->delete_records('local_aibridge_metrics', ['userid' => $userid]);
        $select = 'userid = ? OR relateduserid = ?';
        $rows += $DB->count_records_select('local_aibridge_outbox', $select, [$userid, $userid]);
        $DB->delete_records_select('local_aibridge_outbox', $select, [$userid, $userid]);
        $rows += self::forget_drafts($DB->get_fieldset_select('local_aibridge_alerts', 'id', 'userid = ?', [$userid]));
        $rows += $DB->count_records('local_aibridge_alerts', ['userid' => $userid]);
        $DB->delete_records('local_aibridge_alerts', ['userid' => $userid]);
        $rows += $DB->count_records('local_aibridge_jobs', ['userid' => $userid]);
        $DB->delete_records('local_aibridge_jobs', ['userid' => $userid]);
        // The AI disclosure log must stay complete, so the row stays but no longer points at the person.
        $rows += $DB->count_records('local_aibridge_audit', ['userid' => $userid]);
        $DB->set_field('local_aibridge_audit', 'userid', 0, ['userid' => $userid]);
        $DB->set_field('local_aibridge_alerts', 'senderid', 0, ['senderid' => $userid]);

        $tombstone = self::queue_tombstone($userid);
        \cache::make('local_aibridge', 'dashboards')->purge();
        \local_aibridge\event\learner_data_erased::fire(
            \context_system::instance()->id,
            0,
            ['rows' => $rows, 'tombstone' => $tombstone ? 1 : 0],
            $userid
        );
        return $rows;
    }

    /**
     * Whether pseudonyms have left Moodle, or may have.
     *
     * The dispatcher notes its first delivery to Kafka or an external store. Versions before 1.0.6 did not, so an address
     * in the settings counts as well.
     *
     * @return bool
     */
    public static function stream_used(): bool {
        foreach (['streamused', 'kafkabrokers', 'timescaledsn', 'clickhouseurl', 'mongouri'] as $name) {
            if (config::str($name) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Asks external stores and Kafka consumers to forget a user.
     *
     * The notice is also queued while the stream is off. It waits in the outbox and leaves when the stream is on again.
     *
     * @param int $userid
     * @return bool Whether a tombstone was queued.
     */
    public static function queue_tombstone(int $userid): bool {
        global $DB;
        $pseudonym = pseudonym::of($userid);
        if ($pseudonym === '' || !self::stream_used()) {
            return false;
        }
        $DB->insert_record('local_aibridge_outbox', (object)[
            'eventname' => '\\local_aibridge\\tombstone', 'component' => 'local_aibridge', 'crud' => 'd', 'edulevel' => 0,
            'priority' => 'tombstone', 'contextid' => \context_system::instance()->id, 'courseid' => 0, 'cmid' => 0,
            'userid' => 0, 'relateduserid' => 0, 'objectid' => 0,
            'payload' => json_encode(['pseudonym' => $pseudonym]), 'status' => 'retry', 'retries' => 0,
            'lasterror' => null, 'nextattempt' => 0, 'timecreated' => time(), 'timesent' => 0,
        ]);
        return true;
    }

    /**
     * Deletes the drafting jobs of alerts. They belong to the teacher, but their result names the learner.
     *
     * @param int[] $alertids
     * @return int Deleted jobs.
     */
    public static function forget_drafts(array $alertids): int {
        global $DB;
        $count = 0;
        foreach (array_chunk($alertids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal(
                array_map(static fn($id) => json_encode(['alertid' => (int)$id]), $chunk),
                SQL_PARAMS_NAMED
            );
            $select = "purpose = 'nudge' AND " . $DB->sql_compare_text('request', 255) . " $insql";
            $count += $DB->count_records_select('local_aibridge_jobs', $select, $params);
            $DB->delete_records_select('local_aibridge_jobs', $select, $params);
        }
        return $count;
    }
}
