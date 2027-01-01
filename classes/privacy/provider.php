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

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_aibridge\cache\semantic_cache;

/**
 * Privacy provider.
 *
 * Personal data: activity cubes and outbox rows (course context), engagement alerts and check-in drafts
 * (course context), AI jobs and the AI disclosure log (the context of the call). External stores and
 * language model backends receive pseudonymous or scrubbed data only; they are declared as external
 * locations.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Columns that say something about a person, by table. The cache has no column with a person, but what somebody typed in a
     * question can name one. Columns of the delivery and keys are left out.
     *
     * @var array<string, string[]>
     */
    private const FIELDS = [
        'metrics' => [
            'courseid', 'userid', 'cmid', 'activitytype', 'hourstart', 'dayofweek', 'hourofday', 'events', 'writes',
        ],
        'outbox' => [
            'userid', 'relateduserid', 'eventname', 'component', 'crud', 'edulevel', 'contextid', 'courseid', 'cmid',
            'objectid', 'payload', 'status', 'timecreated', 'timesent',
        ],
        'alerts' => [
            'courseid', 'userid', 'tier', 'zscore', 'baseline', 'recent', 'status', 'draft', 'senderid',
            'timecreated', 'timemodified',
        ],
        'jobs' => ['userid', 'contextid', 'purpose', 'request', 'result', 'status', 'error', 'timecreated', 'timemodified'],
        'audit' => [
            'userid', 'contextid', 'purpose', 'mode', 'provider', 'model', 'prompthash', 'cached', 'redactions',
            'latencyms', 'tokensin', 'tokensout', 'status', 'editratio', 'timecreated', 'timesaved',
        ],
        'cache' => ['contextid', 'purpose', 'prompt', 'embedding', 'response', 'timecreated', 'timeused'],
    ];

    /**
     * Metadata.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        foreach (self::FIELDS as $table => $fields) {
            $texts = array_map(static fn(string $field): string => "privacy:metadata:{$table}:{$field}", $fields);
            $collection->add_database_table(
                "local_aibridge_{$table}",
                array_combine($fields, $texts),
                "privacy:metadata:{$table}"
            );
        }
        $collection->add_external_location_link(
            'aibackend',
            ['prompt' => 'privacy:metadata:aibackend:prompt'],
            'privacy:metadata:aibackend'
        );
        $collection->add_external_location_link('analyticsstore', ['pseudonym' => 'privacy:metadata:analyticsstore:pseudonym',
            'events' => 'privacy:metadata:analyticsstore:events'], 'privacy:metadata:analyticsstore');
        $collection->add_external_location_link('archive', ['pseudonym' => 'privacy:metadata:analyticsstore:pseudonym',
            'events' => 'privacy:metadata:analyticsstore:events'], 'privacy:metadata:archive');
        return $collection;
    }

    /**
     * Contexts with data of a user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        $course = CONTEXT_COURSE;
        $list->add_from_sql("SELECT ctx.id FROM {context} ctx
                               JOIN {local_aibridge_metrics} m ON m.courseid = ctx.instanceid AND ctx.contextlevel = :lvl
                              WHERE m.userid = :u", ['lvl' => $course, 'u' => $userid]);
        $list->add_from_sql("SELECT ctx.id FROM {context} ctx
                               JOIN {local_aibridge_alerts} a ON a.courseid = ctx.instanceid AND ctx.contextlevel = :lvl
                              WHERE a.userid = :u OR a.senderid = :s", ['lvl' => $course, 'u' => $userid, 's' => $userid]);
        $list->add_from_sql(
            "SELECT contextid FROM {local_aibridge_outbox} WHERE userid = :u OR relateduserid = :r",
            ['u' => $userid, 'r' => $userid]
        );
        $list->add_from_sql("SELECT contextid FROM {local_aibridge_jobs} WHERE userid = :u", ['u' => $userid]);
        $list->add_from_sql("SELECT contextid FROM {local_aibridge_audit} WHERE userid = :u", ['u' => $userid]);
        return $list;
    }

    /**
     * Users with data in a context.
     *
     * @param userlist $userlist
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        $id = $context->id;
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_aibridge_outbox} WHERE contextid = :c', ['c' => $id]);
        $userlist->add_from_sql(
            'relateduserid',
            'SELECT relateduserid FROM {local_aibridge_outbox} WHERE contextid = :c',
            ['c' => $id]
        );
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_aibridge_jobs} WHERE contextid = :c', ['c' => $id]);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_aibridge_audit} WHERE contextid = :c', ['c' => $id]);
        if ($context->contextlevel == CONTEXT_COURSE) {
            $userlist->add_from_sql(
                'userid',
                'SELECT userid FROM {local_aibridge_metrics} WHERE courseid = :c',
                ['c' => $context->instanceid]
            );
            $userlist->add_from_sql(
                'userid',
                'SELECT userid FROM {local_aibridge_alerts} WHERE courseid = :c',
                ['c' => $context->instanceid]
            );
            $userlist->add_from_sql(
                'senderid',
                'SELECT senderid FROM {local_aibridge_alerts} WHERE courseid = :c',
                ['c' => $context->instanceid]
            );
        }
    }

    /**
     * Exports a user's data.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        $subcontext = [get_string('pluginname', 'local_aibridge')];
        foreach ($contextlist->get_contexts() as $context) {
            $data = [];
            if ($context->contextlevel == CONTEXT_COURSE) {
                $metrics = $DB->get_records(
                    'local_aibridge_metrics',
                    ['courseid' => $context->instanceid, 'userid' => $userid],
                    'hourstart',
                    'id, cmid, activitytype, hourstart, events, writes'
                );
                $data['activity'] = array_values(array_map(static fn($m) => ['cmid' => (int)$m->cmid,
                    'type' => $m->activitytype, 'hour' => transform::datetime((int)$m->hourstart), 'events' => (int)$m->events,
                    'writes' => (int)$m->writes], $metrics));
                $alerts = $DB->get_records('local_aibridge_alerts', ['courseid' => $context->instanceid, 'userid' => $userid]);
                $data['alerts'] = array_values(array_map(
                    static fn($a) => ['tier' => $a->tier, 'zscore' => (float)$a->zscore,
                    'usualevents' => (float)$a->baseline, 'recentevents' => (float)$a->recent,
                    'status' => $a->status, 'message' => (string)$a->draft, 'time' => transform::datetime((int)$a->timecreated)],
                    $alerts
                ));
                $answered = $DB->get_records('local_aibridge_alerts', ['courseid' => $context->instanceid, 'senderid' => $userid]);
                // The figures belong to the learner. A draft that was not sent is no text of this person.
                $data['checkins'] = array_values(array_map(
                    static fn($a) => ['status' => $a->status, 'time' => transform::datetime((int)$a->timemodified),
                    'message' => $a->status === 'sent' ? self::without_learner((string)$a->draft, (int)$a->userid) : null],
                    $answered
                ));
            }
            $outbox = $DB->get_records_select(
                'local_aibridge_outbox',
                'contextid = ? AND (userid = ? OR relateduserid = ?)',
                [$context->id, $userid, $userid],
                'id',
                'id, eventname, timecreated, status'
            );
            if ($outbox) {
                $data['pendingevents'] = array_values(array_map(static fn($o) => ['event' => $o->eventname,
                    'time' => transform::datetime((int)$o->timecreated), 'status' => $o->status], $outbox));
            }
            $jobs = $DB->get_records('local_aibridge_jobs', ['contextid' => $context->id, 'userid' => $userid]);
            if ($jobs) {
                $data['aijobs'] = array_values(array_map(
                    static fn($j) => ['purpose' => $j->purpose, 'status' => $j->status,
                    'request' => json_decode((string)$j->request, true), 'result' => self::job_result($j),
                    'time' => transform::datetime((int)$j->timecreated)],
                    $jobs
                ));
            }
            $audit = $DB->get_records('local_aibridge_audit', ['contextid' => $context->id, 'userid' => $userid]);
            if ($audit) {
                $data['aicalls'] = array_values(array_map(static fn($a) => ['purpose' => $a->purpose, 'mode' => $a->mode,
                    'provider' => $a->provider, 'model' => $a->model, 'status' => $a->status,
                    'editratio' => $a->editratio === null ? null : (float)$a->editratio,
                    'time' => transform::datetime((int)$a->timecreated)], $audit));
            }
            $data = array_filter($data);
            if ($data) {
                writer::with_context($context)->export_data($subcontext, (object)$data);
            }
        }
    }

    /**
     * Result of a drafting job for the export to the person who asked for it.
     *
     * @param \stdClass $job
     * @return array|null Null when there is none, or when it is about a learner who can no longer be told from the text.
     */
    private static function job_result(\stdClass $job): ?array {
        global $DB;
        $result = json_decode((string)$job->result, true);
        if (!is_array($result) || $job->purpose !== 'nudge') {
            return is_array($result) ? $result : null;
        }
        $alertid = (int)(json_decode((string)$job->request, true)['alertid'] ?? 0);
        $learnerid = (int)$DB->get_field('local_aibridge_alerts', 'userid', ['id' => $alertid]);
        if (!$learnerid) {
            return null;
        }
        array_walk_recursive($result, static function (&$value) use ($learnerid) {
            $value = is_string($value) ? self::without_learner($value, $learnerid) : $value;
        });
        return $result;
    }

    /**
     * Takes the name of a learner out of a check-in message, for the export to its author.
     *
     * @param string $text
     * @param int $learnerid
     * @return string
     */
    private static function without_learner(string $text, int $learnerid): string {
        $learner = \core_user::get_user($learnerid, 'id, firstname, lastname');
        $first = trim($learner->firstname ?? '');
        $last = trim($learner->lastname ?? '');
        $full = trim("{$first} {$last}");
        if ($full === '') {
            return $text;
        }
        $names = array_filter([$full, $first, $last, ...preg_split('/\s+/u', $full)], 'strlen');
        usort($names, static fn($a, $b) => strlen($b) <=> strlen($a));
        $names = implode('|', array_map(static fn($name) => preg_quote($name, '/'), $names));
        $replacement = '[' . get_string('privacy:learner', 'local_aibridge') . ']';
        return preg_replace_callback("/(?<![\p{L}\p{N}])(?:{$names})(?![\p{L}\p{N}])/iu", static fn() => $replacement, $text) ?? '';
    }

    /**
     * Deletes all data in a context.
     *
     * @param \context $context
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context->contextlevel == CONTEXT_COURSE) {
            $DB->delete_records('local_aibridge_metrics', ['courseid' => $context->instanceid]);
            $DB->delete_records('local_aibridge_alerts', ['courseid' => $context->instanceid]);
        }
        // Erasure notices belong to the system context, but have to reach the external stores.
        $DB->delete_records_select('local_aibridge_outbox', "contextid = ? AND priority <> 'tombstone'", [$context->id]);
        $DB->delete_records('local_aibridge_jobs', ['contextid' => $context->id]);
        semantic_cache::forget_context((int)$context->id);
        $DB->set_field('local_aibridge_audit', 'userid', 0, ['contextid' => $context->id]);
    }

    /**
     * Deletes a user's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            self::delete_users_in_context($context, [$userid]);
        }
        if ($contextlist->count()) {
            erasure::queue_tombstone($userid);
        }
    }

    /**
     * Deletes several users' data in a context.
     *
     * No erasure notice is sent: this removes one context, for example an expired course, while a notice makes Kafka and
     * the external store forget everything about the person, also from other courses.
     *
     * @param approved_userlist $userlist
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        self::delete_users_in_context($userlist->get_context(), array_map('intval', $userlist->get_userids()));
    }

    /**
     * Shared deletion.
     *
     * @param \context $context
     * @param int[] $userids
     * @return void
     */
    private static function delete_users_in_context(\context $context, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        if ($context->contextlevel == CONTEXT_COURSE) {
            $DB->delete_records_select(
                'local_aibridge_metrics',
                "courseid = :c AND userid $insql",
                ['c' => $context->instanceid] + $params
            );
            erasure::forget_drafts($DB->get_fieldset_select(
                'local_aibridge_alerts',
                'id',
                "courseid = :c AND userid $insql",
                ['c' => $context->instanceid] + $params
            ));
            $DB->delete_records_select(
                'local_aibridge_alerts',
                "courseid = :c AND userid $insql",
                ['c' => $context->instanceid] + $params
            );
            $DB->set_field_select(
                'local_aibridge_alerts',
                'senderid',
                0,
                "courseid = :c AND senderid $insql",
                ['c' => $context->instanceid] + $params
            );
        }
        [$insql2, $params2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'r');
        $DB->delete_records_select(
            'local_aibridge_outbox',
            "contextid = :c AND (userid $insql OR relateduserid $insql2)",
            ['c' => $context->id] + $params + $params2
        );
        $DB->delete_records_select('local_aibridge_jobs', "contextid = :c AND userid $insql", ['c' => $context->id] + $params);
        $DB->set_field_select(
            'local_aibridge_audit',
            'userid',
            0,
            "contextid = :c AND userid $insql",
            ['c' => $context->id] + $params
        );
    }
}
