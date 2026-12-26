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

namespace local_aibridge\analytics;

use local_aibridge\local\config;
use local_aibridge\privacy\k_anonymity;

/**
 * Course engagement figures from the activity cubes: overview, weekly heatmap, friction matrix.
 *
 * All results are aggregates. Cells built from fewer learners than the k-anonymity threshold are
 * suppressed, and Laplace noise is added when the admin set an epsilon.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class engagement {
    /** @var string[] Activity types a filter may name. */
    public const TYPES = ['quiz', 'assign', 'forum', 'h5p', 'resource', 'login', 'other'];

    /**
     * Shared WHERE clause of a course, window and filters.
     *
     * @param int $courseid
     * @param int $from
     * @param int $to
     * @param array $filters type (activity type), cmid, groupid (learners of one group), userids (explicit list).
     * @return array{0: string, 1: array}
     */
    public static function where(int $courseid, int $from, int $to, array $filters = []): array {
        global $DB;
        $sql = 'm.courseid = :courseid AND m.hourstart >= :from AND m.hourstart < :to';
        $params = ['courseid' => $courseid, 'from' => $from, 'to' => $to];
        $type = (string)($filters['type'] ?? $filters['activitytype'] ?? '');
        if (in_array($type, self::TYPES, true)) {
            $sql .= ' AND m.activitytype = :type';
            $params['type'] = $type;
        }
        if (!isset($filters['userids'])) {
            // Only learners: the clicks of teachers would distort every figure.
            [$learnersql, $learnerparams] = get_enrolled_sql(
                \context_course::instance($courseid),
                'mod/quiz:attempt',
                (int)($filters['groupid'] ?? 0),
                true
            );
            $sql .= " AND m.userid IN ($learnersql)";
            $params += $learnerparams;
        }
        if (!empty($filters['cmid'])) {
            $sql .= ' AND m.cmid = :cmid';
            $params['cmid'] = (int)$filters['cmid'];
        }
        if (isset($filters['userids'])) {
            $ids = array_map('intval', $filters['userids']) ?: [0];
            [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'u');
            $sql .= " AND m.userid $insql";
            $params += $inparams;
        }
        return [$sql, $params];
    }

    /**
     * Learner ids of a course, optionally of one group. Only students count, not teachers.
     *
     * @param int $courseid
     * @param int $groupid
     * @return int[]
     */
    public static function learners(int $courseid, int $groupid = 0): array {
        $context = \context_course::instance($courseid);
        $users = get_enrolled_users($context, 'mod/quiz:attempt', $groupid, 'u.id', null, 0, 0, true);
        return array_map('intval', array_keys($users));
    }

    /**
     * Headline figures.
     *
     * @param int $courseid
     * @param int $from
     * @param int $to
     * @param array $filters
     * @return array
     */
    public static function overview(int $courseid, int $from, int $to, array $filters = []): array {
        global $DB;
        [$where, $params] = self::where($courseid, $from, $to, $filters);
        $row = $DB->get_record_sql("SELECT COUNT(DISTINCT m.userid) AS learners, COALESCE(SUM(m.events), 0) AS events,
                                           COALESCE(SUM(m.writes), 0) AS writes
                                      FROM {local_aibridge_metrics} m WHERE $where", $params);
        $enrolled = count($filters['userids'] ?? self::learners($courseid));
        $alerts = $DB->count_records_select(
            'local_aibridge_alerts',
            "courseid = ? AND status IN ('open', 'drafted')",
            [$courseid]
        );
        $k = config::int('mink');
        $active = (int)$row->learners;
        return [
            'enrolled' => $enrolled,
            'active' => $active < $k && $active > 0 ? null : $active,
            'activeshare' => $enrolled && $active >= $k ? round(100 * $active / $enrolled) : null,
            'events' => (int)$row->events,
            'writes' => (int)$row->writes,
            'eventsperlearner' => $active >= $k ? round((int)$row->events / $active, 1) : null,
            'alerts' => $alerts,
        ];
    }

    /**
     * Activity by weekday and hour, Monday first.
     *
     * @param int $courseid
     * @param int $from
     * @param int $to
     * @param array $filters
     * @return array{cells: array, max: int, suppressed: int} cells[day][hour] = {events, suppressed}.
     */
    public static function heatmap(int $courseid, int $from, int $to, array $filters = []): array {
        global $DB;
        [$where, $params] = self::where($courseid, $from, $to, $filters);
        $rows = $DB->get_records_sql("SELECT " . $DB->sql_concat('m.dayofweek', "'_'", 'm.hourofday') . " AS cell,
                                             m.dayofweek, m.hourofday, SUM(m.events) AS events,
                                             COUNT(DISTINCT m.userid) AS learners
                                        FROM {local_aibridge_metrics} m
                                       WHERE $where
                                    GROUP BY m.dayofweek, m.hourofday", $params);
        $k = config::int('mink');
        $cells = [];
        $max = 0;
        $suppressed = 0;
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $row = $rows["{$d}_{$h}"] ?? null;
                $hidden = $row && (int)$row->learners < $k;
                $events = $row && !$hidden ? max(0, (int)round(k_anonymity::noise((float)$row->events))) : 0;
                $suppressed += $hidden ? 1 : 0;
                $cells[$d][$h] = ['events' => $events, 'suppressed' => $hidden];
                $max = max($max, $events);
            }
        }
        return ['cells' => $cells, 'max' => $max, 'suppressed' => $suppressed];
    }

    /**
     * Friction matrix: effort spent on each activity against the outcome.
     *
     * Effort is events per active learner; outcome is the completion rate, or the mean grade where the
     * activity is graded and has no completion. High effort with a low outcome is where learners struggle.
     *
     * @param int $courseid
     * @param int $from
     * @param int $to
     * @param array $filters
     * @return array[] One row per activity: cmid, name, modname, url, learners, effort, success (0 to 1), quadrant.
     */
    public static function friction(int $courseid, int $from, int $to, array $filters = []): array {
        global $DB;
        unset($filters['cmid']);
        [$where, $params] = self::where($courseid, $from, $to, $filters);
        $rows = $DB->get_records_sql("SELECT m.cmid, SUM(m.events) AS events, COUNT(DISTINCT m.userid) AS learners
                                        FROM {local_aibridge_metrics} m
                                       WHERE $where AND m.cmid > 0
                                    GROUP BY m.cmid", $params);
        if (!$rows) {
            return [];
        }
        $k = config::int('mink');
        $modinfo = get_fast_modinfo($courseid);
        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($rows), SQL_PARAMS_NAMED, 'cm');
        $usersql = '';
        if (isset($filters['userids'])) {
            [$usersql, $userparams] = $DB->get_in_or_equal($filters['userids'] ?: [0], SQL_PARAMS_NAMED, 'u');
            $usersql = " AND userid $usersql";
            $inparams += $userparams;
        }
        $completion = $DB->get_records_sql("SELECT coursemoduleid, COUNT(1) AS done
                                              FROM {course_modules_completion}
                                             WHERE coursemoduleid $insql AND completionstate > 0 $usersql
                                          GROUP BY coursemoduleid", $inparams);
        $grades = self::mean_grades($courseid, $filters['userids'] ?? null);
        $out = [];
        foreach ($rows as $cmid => $row) {
            $learners = (int)$row->learners;
            if ($learners < $k || !isset($modinfo->cms[$cmid])) {
                continue;
            }
            $cm = $modinfo->cms[$cmid];
            $outcome = null;
            if ($cm->completion) {
                $outcome = min(1.0, (int)($completion[$cmid]->done ?? 0) / $learners);
            } else if (isset($grades[$cm->modname . ':' . $cm->instance])) {
                $outcome = $grades[$cm->modname . ':' . $cm->instance];
            }
            if ($outcome === null) {
                continue;
            }
            $out[] = ['cmid' => (int)$cmid, 'name' => $cm->get_formatted_name(['escape' => false]),
                'modname' => $cm->modname, 'url' => $cm->url ? $cm->url->out(false) : '', 'learners' => $learners,
                'effort' => round((int)$row->events / $learners, 1), 'success' => round($outcome, 3)];
        }
        $efforts = array_column($out, 'effort');
        $median = $efforts ? self::median($efforts) : 0;
        foreach ($out as &$item) {
            $item['quadrant'] = ($item['effort'] > $median ? 'higheffort' : 'loweffort') . '_' .
                ($item['success'] < 0.6 ? 'lowsuccess' : 'highsuccess');
        }
        unset($item);
        usort($out, static fn($a, $b) => [$b['quadrant'] === 'higheffort_lowsuccess', $b['effort']]
            <=> [$a['quadrant'] === 'higheffort_lowsuccess', $a['effort']]);
        return $out;
    }

    /**
     * Mean normalised grade per graded activity, keyed "modname:instance".
     *
     * @param int $courseid
     * @param int[]|null $userids Only grades of these learners, null for all.
     * @return array<string, float>
     */
    private static function mean_grades(int $courseid, ?array $userids = null): array {
        global $DB;
        $usersql = '';
        $params = ['courseid' => $courseid];
        if ($userids !== null) {
            [$insql, $inparams] = $DB->get_in_or_equal($userids ?: [0], SQL_PARAMS_NAMED, 'u');
            $usersql = " AND gg.userid $insql";
            $params += $inparams;
        }
        $rows = $DB->get_records_sql("SELECT gi.id, gi.itemmodule, gi.iteminstance,
                                             AVG((gg.finalgrade - gi.grademin) / (gi.grademax - gi.grademin)) AS mean,
                                             COUNT(gg.id) AS n
                                        FROM {grade_items} gi
                                        JOIN {grade_grades} gg ON gg.itemid = gi.id AND gg.finalgrade IS NOT NULL $usersql
                                       WHERE gi.courseid = :courseid AND gi.itemtype = 'mod' AND gi.grademax > gi.grademin
                                    GROUP BY gi.id, gi.itemmodule, gi.iteminstance", $params);
        $out = [];
        foreach ($rows as $row) {
            if ((int)$row->n >= config::int('mink')) {
                $out[$row->itemmodule . ':' . $row->iteminstance] = (float)$row->mean;
            }
        }
        return $out;
    }

    /**
     * Median.
     *
     * @param float[] $values
     * @return float
     */
    public static function median(array $values): float {
        sort($values);
        $n = count($values);
        return $n ? ($n % 2 ? (float)$values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2) : 0.0;
    }

    /**
     * Activities whose deadline passed in the last 14 days without a submission or attempt by the learner.
     *
     * @param int $courseid
     * @param int $userid
     * @return string[] Activity names.
     */
    public static function missed_deadlines(int $courseid, int $userid): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $now = time();
        $since = $now - 14 * DAYSECS;
        $names = [];
        // Only what the learner can see: a name of a hidden activity must not get into a message.
        foreach (get_fast_modinfo($courseid, $userid)->get_cms() as $cm) {
            if (!in_array($cm->modname, ['assign', 'quiz'], true) || !$cm->uservisible) {
                continue;
            }
            $deadline = $cm->modname === 'assign' ? self::open_assignment($cm, $userid) : self::open_quiz($cm, $userid);
            if ($deadline > $since && $deadline < $now) {
                $names[] = $cm->get_formatted_name(['escape' => false]);
            }
        }
        return array_slice($names, 0, 5);
    }

    /**
     * Deadline of an assignment the learner has not handed in, with extensions, exceptions and work of the group.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return int Zero when there is no deadline or nothing is missing.
     */
    private static function open_assignment(\cm_info $cm, int $userid): int {
        $assign = new \assign($cm->context, $cm, $cm->get_course());
        $assign->update_effective_access($userid);
        $instance = $assign->get_instance($userid);
        if (!$instance->duedate || !$assign->is_any_submission_plugin_enabled()) {
            return 0;
        }
        $submission = $instance->teamsubmission ? $assign->get_group_submission($userid, 0, false)
            : $assign->get_user_submission($userid, false);
        if ($submission && $submission->status === ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
            return 0;
        }
        $flags = $assign->get_user_flags($userid, false);
        return max((int)$instance->duedate, (int)($flags->extensionduedate ?? 0));
    }

    /**
     * Closing time of a quiz the learner has not attempted, with exceptions.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return int Zero when there is no closing time or an attempt exists.
     */
    private static function open_quiz(\cm_info $cm, int $userid): int {
        global $DB;
        if ($DB->record_exists('quiz_attempts', ['quiz' => $cm->instance, 'userid' => $userid, 'preview' => 0])) {
            return 0;
        }
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        return (int)quiz_update_effective_access($quiz, $userid)->timeclose;
    }

    /**
     * Daily events per learner over a window, for the anomaly detector.
     *
     * @param int $courseid
     * @param int $from
     * @param int $to
     * @return array<int, array<int, int>> userid => [day index => events].
     */
    public static function daily(int $courseid, int $from, int $to): array {
        global $DB;
        $rs = $DB->get_recordset_sql(
            "SELECT m.id, m.userid, m.hourstart, m.events FROM {local_aibridge_metrics} m
                                       WHERE m.courseid = ? AND m.hourstart >= ? AND m.hourstart < ?",
            [$courseid, $from, $to]
        );
        $out = [];
        foreach ($rs as $row) {
            $day = intdiv((int)$row->hourstart - $from, DAYSECS);
            $out[(int)$row->userid][$day] = ($out[(int)$row->userid][$day] ?? 0) + (int)$row->events;
        }
        $rs->close();
        return $out;
    }
}
