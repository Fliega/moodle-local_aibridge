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

namespace local_aibridge\streaming;

use local_aibridge\local\config;
use local_aibridge\local\pseudonym;
use local_aibridge\privacy\erasure;
use local_aibridge\storage\factory;
use local_aibridge\telemetry\caliper_mapper;
use local_aibridge\telemetry\verbs;
use local_aibridge\telemetry\xapi_mapper;

/**
 * Empties the outbox: aggregates new events into the dashboard cubes, then delivers them.
 *
 * Row states: pending (new), retry (aggregated, waiting for delivery), sent, dlq. Aggregation and the move
 * to retry happen in one transaction, so a crash can never count an event twice. Delivery goes to Kafka when
 * it is on, otherwise straight to the storage driver ("direct mode"). Failed deliveries back off
 * exponentially (1, 2, 4 ... 64 minutes) and land in the dead-letter queue after the configured retries.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dispatcher {
    /** @var int Longest backoff, in seconds. */
    public const MAX_BACKOFF = 3600;

    /**
     * Activity type of an event, for the cubes.
     *
     * @param string $component
     * @param string $eventname
     * @return string
     */
    public static function activity_type(string $component, string $eventname): string {
        if ($eventname === '\\core\\event\\user_loggedin') {
            return 'login';
        }
        return match ($component) {
            'mod_quiz' => 'quiz',
            'mod_assign' => 'assign',
            'mod_forum' => 'forum',
            'mod_h5pactivity', 'mod_hvp', 'core_h5p' => 'h5p',
            'mod_resource', 'mod_page', 'mod_book', 'mod_url', 'mod_folder', 'mod_label' => 'resource',
            default => 'other',
        };
    }

    /**
     * Seconds to wait before the next delivery attempt.
     *
     * @param int $retries Failed attempts so far, at least 1.
     * @return int
     */
    public static function backoff(int $retries): int {
        return (int)min(self::MAX_BACKOFF, 60 * (2 ** max(0, $retries - 1)));
    }

    /**
     * One run.
     *
     * @param int|null $now For tests.
     * @return array{aggregated: int, sent: int, failed: int, dlq: int, mode: string}
     */
    public static function run(?int $now = null): array {
        $now ??= time();
        $limit = max(10, config::int('outboxbatch'));
        $aggregated = self::aggregate($limit);
        return ['aggregated' => $aggregated] + self::deliver($limit, $now);
    }

    /**
     * Adds new events to the cubes and marks them for delivery.
     *
     * @param int $limit
     * @return int Rows processed.
     */
    public static function aggregate(int $limit): int {
        global $DB;
        $rows = $DB->get_records(
            'local_aibridge_outbox',
            ['status' => 'pending'],
            'id ASC',
            'id, eventname, component, crud, courseid, cmid, userid, timecreated',
            0,
            $limit
        );
        if (!$rows) {
            return 0;
        }
        $timezone = \core_date::get_server_timezone_object();
        $cubes = [];
        foreach ($rows as $row) {
            if ((int)$row->userid <= 0 || (int)$row->courseid <= SITEID) {
                continue;
            }
            $hourstart = intdiv((int)$row->timecreated, HOURSECS) * HOURSECS;
            $type = self::activity_type((string)$row->component, (string)$row->eventname);
            $key = implode(':', [(int)$row->courseid, (int)$row->userid, (int)$row->cmid, $type, $hourstart]);
            if (!isset($cubes[$key])) {
                $local = (new \DateTime('@' . $hourstart))->setTimezone($timezone);
                $cubes[$key] = ['courseid' => (int)$row->courseid, 'userid' => (int)$row->userid, 'cmid' => (int)$row->cmid,
                    'activitytype' => $type, 'hourstart' => $hourstart, 'dayofweek' => (int)$local->format('N') - 1,
                    'hourofday' => (int)$local->format('G'), 'events' => 0, 'writes' => 0];
            }
            $cubes[$key]['events']++;
            if (in_array($row->crud, ['c', 'u'], true)) {
                $cubes[$key]['writes']++;
            }
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($cubes as $cube) {
                self::upsert($cube);
            }
            [$insql, $params] = $DB->get_in_or_equal(array_keys($rows));
            $DB->execute("UPDATE {local_aibridge_outbox} SET status = 'retry', nextattempt = 0 WHERE id $insql", $params);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if (!$transaction->is_disposed()) {
                $transaction->rollback($e);
            }
            throw $e;
        }
        return count($rows);
    }

    /**
     * Adds counts to one cube row.
     *
     * @param array $cube
     * @return void
     */
    private static function upsert(array $cube): void {
        global $DB;
        $where = ['courseid' => $cube['courseid'], 'userid' => $cube['userid'], 'cmid' => $cube['cmid'],
            'activitytype' => $cube['activitytype'], 'hourstart' => $cube['hourstart']];
        $id = $DB->get_field('local_aibridge_metrics', 'id', $where);
        if ($id) {
            $DB->execute(
                'UPDATE {local_aibridge_metrics} SET events = events + ?, writes = writes + ? WHERE id = ?',
                [$cube['events'], $cube['writes'], $id]
            );
        } else {
            $DB->insert_record('local_aibridge_metrics', (object)$cube);
        }
    }

    /**
     * Where events go at the moment.
     *
     * @return string kafka, direct (external store) or local (nothing leaves Moodle).
     */
    public static function mode(): string {
        if (kafka_producer::enabled()) {
            return 'kafka';
        }
        return factory::get()->name() === 'moodle_sql' ? 'local' : 'direct';
    }

    /**
     * Delivers events waiting for delivery.
     *
     * While nothing leaves Moodle, erasure notices wait if an earlier delivery may have left data elsewhere.
     *
     * @param int $limit
     * @param int $now
     * @return array{sent: int, failed: int, dlq: int, mode: string}
     */
    public static function deliver(int $limit, int $now): array {
        global $DB;
        $mode = self::mode();
        $hold = $mode === 'local' && erasure::stream_used() ? " AND priority <> 'tombstone'" : '';
        $rows = $DB->get_records_select(
            'local_aibridge_outbox',
            "status = 'retry' AND nextattempt <= ?" . $hold,
            [$now],
            'id ASC',
            '*',
            0,
            $limit
        );
        if (!$rows) {
            return ['sent' => 0, 'failed' => 0, 'dlq' => 0, 'mode' => $mode];
        }
        if ($mode !== 'local' && !config::bool('streamused')) {
            // Before the delivery: also a failed one may have reached the other side in part.
            set_config('streamused', 1, 'local_aibridge');
        }
        try {
            if ($mode === 'kafka') {
                self::to_kafka($rows);
            } else if ($mode === 'direct') {
                self::to_store(factory::get(), $rows);
            }
            [$insql, $params] = $DB->get_in_or_equal(array_keys($rows));
            $DB->execute(
                "UPDATE {local_aibridge_outbox} SET status = 'sent', timesent = ?, lasterror = NULL WHERE id $insql",
                array_merge([$now], $params)
            );
            return ['sent' => count($rows), 'failed' => 0, 'dlq' => 0, 'mode' => $mode];
        } catch (\Exception $e) {
            $error = \core_text::substr(\local_aibridge\client\http::sanitise($e->getMessage()), 0, 255);
            mtrace('local_aibridge: delivery failed: ' . $error);
            return ['sent' => 0] + self::failed($rows, $error, $now) + ['mode' => $mode];
        }
    }

    /**
     * Publishes rows to Kafka.
     *
     * @param array $rows
     * @return void
     */
    private static function to_kafka(array $rows): void {
        $producer = new kafka_producer();
        $xapi = topic_manager::topic('events_xapi');
        foreach ($rows as $row) {
            if ($row->priority === 'tombstone') {
                $payload = json_decode((string)$row->payload, true) ?: [];
                $producer->produce(topic_manager::topic_for('tombstone'), (string)($payload['pseudonym'] ?? ''), null);
                continue;
            }
            $actor = pseudonym::of((int)$row->userid);
            $producer->produce(
                topic_manager::topic_for((string)$row->priority),
                $actor ?: 'system',
                json_encode(self::envelope($row), JSON_UNESCAPED_SLASHES)
            );
            $producer->produce($xapi, $actor ?: 'system', json_encode(self::statement($row), JSON_UNESCAPED_SLASHES));
        }
        $producer->flush();
    }

    /**
     * Writes rows to the storage driver.
     *
     * @param \local_aibridge\storage\driver $driver
     * @param array $rows
     * @return void
     */
    private static function to_store(\local_aibridge\storage\driver $driver, array $rows): void {
        $events = [];
        foreach ($rows as $row) {
            if ($row->priority === 'tombstone') {
                $payload = json_decode((string)$row->payload, true) ?: [];
                if (!empty($payload['pseudonym'])) {
                    $driver->erase((string)$payload['pseudonym']);
                }
                continue;
            }
            $statement = self::statement($row);
            $events[] = ['id' => (int)$row->id, 'actor' => pseudonym::of((int)$row->userid) ?: 'system',
                'verb' => verbs::of((string)$row->eventname, (string)$row->crud)['xapi'], 'object' => verbs::object_iri($row),
                'courseid' => (int)$row->courseid, 'time' => (int)$row->timecreated, 'statement' => $statement];
        }
        $driver->write($events);
    }

    /**
     * Raw event, pseudonymised, as published on the event topics.
     *
     * @param \stdClass $row
     * @return array
     */
    public static function envelope(\stdClass $row): array {
        return ['site' => pseudonym::site(), 'id' => (int)$row->id, 'eventname' => (string)$row->eventname,
            'component' => (string)$row->component, 'crud' => (string)$row->crud, 'edulevel' => (int)$row->edulevel,
            'courseid' => (int)$row->courseid, 'cmid' => (int)$row->cmid, 'objectid' => (int)$row->objectid,
            'actor' => pseudonym::of((int)$row->userid), 'related' => pseudonym::of((int)$row->relateduserid),
            'time' => (int)$row->timecreated, 'payload' => json_decode((string)$row->payload, true)];
    }

    /**
     * Statement in the configured telemetry format.
     *
     * @param \stdClass $row
     * @return array
     */
    public static function statement(\stdClass $row): array {
        return config::str('telemetryformat') === 'caliper' ? caliper_mapper::map($row) : xapi_mapper::map($row);
    }

    /**
     * Records a failed delivery: backoff, or dead-letter queue after too many attempts.
     *
     * @param array $rows
     * @param string $error
     * @param int $now
     * @return array{failed: int, dlq: int}
     */
    private static function failed(array $rows, string $error, int $now): array {
        global $DB;
        $max = max(1, config::int('maxretries'));
        $dead = [];
        foreach ($rows as $row) {
            $retries = (int)$row->retries + 1;
            if ($retries > $max) {
                $dead[] = (int)$row->id;
                continue;
            }
            $DB->update_record('local_aibridge_outbox', (object)['id' => $row->id, 'retries' => $retries,
                'lasterror' => $error, 'nextattempt' => $now + self::backoff($retries)]);
        }
        if ($dead) {
            [$insql, $params] = $DB->get_in_or_equal($dead);
            $DB->execute(
                "UPDATE {local_aibridge_outbox} SET status = 'dlq', lasterror = ? WHERE id $insql",
                array_merge([$error], $params)
            );
            \local_aibridge\event\events_deadlettered::fire(
                \context_system::instance()->id,
                0,
                ['count' => count($dead), 'retries' => $max]
            );
            self::alert(count($dead), $error);
        }
        return ['failed' => count($rows) - count($dead), 'dlq' => count($dead)];
    }

    /**
     * Notifies the people who manage the dead-letter queue.
     *
     * @param int $count
     * @param string $error
     * @return void
     */
    private static function alert(int $count, string $error): void {
        $context = \context_system::instance();
        $url = new \moodle_url('/local/aibridge/lakehouse.php', ['view' => 'dlq']);
        foreach (get_users_by_capability($context, 'local/aibridge:managedlq', 'u.*', '', 0, 20) as $user) {
            $message = new \core\message\message();
            $message->component = 'local_aibridge';
            $message->name = 'dlqalert';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string('dlqalertsubject', 'local_aibridge', $count);
            $message->fullmessage = get_string('dlqalertbody', 'local_aibridge', ['count' => $count, 'error' => $error,
                'url' => $url->out(false)]);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('dlq', 'local_aibridge');
            message_send($message);
        }
    }

    /**
     * Moves dead-letter rows back for delivery.
     *
     * @param int[] $ids Empty for all.
     * @return int Moved rows.
     */
    public static function replay(array $ids = []): int {
        global $DB;
        $where = "status = 'dlq'";
        $params = [];
        if ($ids) {
            [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $ids));
            $where .= " AND id $insql";
        }
        $count = $DB->count_records_select('local_aibridge_outbox', $where, $params);
        if ($count) {
            $DB->execute(
                "UPDATE {local_aibridge_outbox} SET status = 'retry', retries = 0, nextattempt = 0 WHERE $where",
                $params
            );
            \local_aibridge\event\dlq_replayed::fire(\context_system::instance()->id, 0, ['count' => $count]);
        }
        return $count;
    }

    /**
     * Deletes dead-letter rows.
     *
     * @param int[] $ids Empty for all.
     * @return int
     */
    public static function discard(array $ids = []): int {
        global $DB;
        $where = "status = 'dlq'";
        $params = [];
        if ($ids) {
            [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $ids));
            $where .= " AND id $insql";
        }
        $count = $DB->count_records_select('local_aibridge_outbox', $where, $params);
        if ($count) {
            $DB->delete_records_select('local_aibridge_outbox', $where, $params);
            \local_aibridge\event\dlq_discarded::fire(\context_system::instance()->id, 0, ['count' => $count]);
        }
        return $count;
    }
}
