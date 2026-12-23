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

namespace local_aibridge\observer;

use local_aibridge\local\config;

/**
 * Captures Moodle events into the transactional outbox.
 *
 * The observer runs inside the request of every page, so it does as little as possible: events are kept in
 * memory and written with one bulk insert when the request ends. Aggregation, telemetry mapping and delivery
 * happen later in {@see \local_aibridge\task\dispatch_outbox}.
 *
 * Writing at shutdown rather than per event also means that an event whose transaction was rolled back is
 * never stored: Moodle only dispatches events to observers after the commit.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class event_observer {
    /** @var string[] Events that go to the critical topic: they must arrive, in order, with replication 3. */
    public const CRITICAL = [
        '\\mod_quiz\\event\\attempt_submitted',
        '\\mod_quiz\\event\\attempt_becameoverdue',
        '\\mod_assign\\event\\assessable_submitted',
        '\\mod_assign\\event\\submission_graded',
        '\\core\\event\\user_graded',
        '\\core\\event\\course_module_completion_updated',
        '\\core\\event\\course_completed',
        '\\core\\event\\user_enrolment_created',
        '\\core\\event\\user_enrolment_deleted',
    ];

    /** @var array Events waiting for the end of the request. */
    private static array $buffer = [];

    /** @var bool Whether the shutdown flush is registered. */
    private static bool $registered = false;

    /** @var int Upper limit of buffered events per request; bulk scripts flush early. */
    private const FLUSH_AT = 500;

    /**
     * Observer for every event.
     *
     * @param \core\event\base $event
     * @return void
     */
    public static function capture(\core\event\base $event): void {
        if (!config::bool('pulseenabled') || during_initial_install()) {
            return;
        }
        $data = $event->get_data();
        if ($data['component'] === 'local_aibridge' || $event->anonymous) {
            // Own events would loop through the outbox; anonymous ones must stay anonymous.
            return;
        }
        $components = config::lines('capturecomponents');
        $critical = in_array($data['eventname'], self::CRITICAL, true);
        if ($components && !$critical && !in_array($data['component'], $components, true)) {
            return;
        }
        self::$buffer[] = [
            'eventname' => \core_text::substr((string)$data['eventname'], 0, 255),
            'component' => \core_text::substr((string)$data['component'], 0, 100),
            'crud' => (string)$data['crud'],
            'edulevel' => (int)$data['edulevel'],
            'priority' => in_array($data['eventname'], self::CRITICAL, true) ? 'critical' : 'highfreq',
            'contextid' => (int)$data['contextid'],
            'courseid' => (int)$data['courseid'],
            'cmid' => (int)$data['contextlevel'] === CONTEXT_MODULE ? (int)$data['contextinstanceid'] : 0,
            'userid' => (int)$data['userid'],
            'relateduserid' => (int)$data['relateduserid'],
            'objectid' => (int)$data['objectid'],
            'payload' => self::payload($data),
            'status' => 'pending',
            'retries' => 0,
            'lasterror' => null,
            'nextattempt' => 0,
            'timecreated' => (int)$data['timecreated'],
            'timesent' => 0,
        ];
        if (count(self::$buffer) >= self::FLUSH_AT) {
            self::flush();
        }
        if (!self::$registered) {
            self::$registered = true;
            \core_shutdown_manager::register_function([self::class, 'flush']);
        }
    }

    /**
     * Small JSON with the details the mappers need: object table and numeric values of other.
     *
     * Free text in other (search terms, file names) is dropped, so the outbox never holds personal text.
     *
     * @param array $data Event data.
     * @return string|null
     */
    private static function payload(array $data): ?string {
        $out = [];
        if (!empty($data['objecttable'])) {
            $out['objecttable'] = (string)$data['objecttable'];
        }
        foreach ((array)($data['other'] ?? []) as $key => $value) {
            if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value) && strlen($value) < 20)) {
                $out['other'][(string)$key] = $value + 0;
            } else if (is_bool($value)) {
                $out['other'][(string)$key] = $value;
            }
        }
        $out['contextlevel'] = (int)$data['contextlevel'];
        $out['contextinstanceid'] = (int)$data['contextinstanceid'];
        return json_encode($out);
    }

    /**
     * Writes the buffered events.
     *
     * @return void
     */
    public static function flush(): void {
        global $DB;
        if (!self::$buffer) {
            return;
        }
        $rows = self::$buffer;
        self::$buffer = [];
        try {
            $DB->insert_records('local_aibridge_outbox', $rows);
        } catch (\Exception $e) {
            // Losing telemetry must never break the page the learner is on.
            debugging('local_aibridge could not store ' . count($rows) . ' events: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Number of buffered events, for tests.
     *
     * @return int
     */
    public static function buffered(): int {
        return count(self::$buffer);
    }

    /**
     * Observer for user deletion: erase everything CoursePulse holds about the person.
     *
     * @param \core\event\user_deleted $event
     * @return void
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        // Events of the deleted user still waiting in the buffer must not be written afterwards.
        self::$buffer = array_values(array_filter(self::$buffer, static fn($row) =>
            $row['userid'] !== (int)$event->objectid && $row['relateduserid'] !== (int)$event->objectid));
        \local_aibridge\privacy\erasure::erase_user((int)$event->objectid);
    }
}
