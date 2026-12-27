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
 * Answers analytics questions through a validated query spec, never through SQL from a model.
 *
 * The model only fills in a small JSON spec (metric, grouping, window, filters). Every value is checked
 * against an allow-list, and the SQL is assembled from fixed fragments with bound parameters, restricted to
 * the courses the user may see and to learners only. Results go through k-anonymity like every dashboard.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class nl_query_builder {
    /** @var string[] Metrics and their SQL aggregate. */
    private const METRIC_SQL = [
        'events' => 'SUM(m.events)',
        'writes' => 'SUM(m.writes)',
        'active_learners' => 'COUNT(DISTINCT m.userid)',
        'quiz_attempts' => "SUM(CASE WHEN m.activitytype = 'quiz' THEN m.writes ELSE 0 END)",
        'submissions' => "SUM(CASE WHEN m.activitytype = 'assign' THEN m.writes ELSE 0 END)",
        'forum_posts' => "SUM(CASE WHEN m.activitytype = 'forum' THEN m.writes ELSE 0 END)",
    ];

    /** @var string[] Groupings and their SQL expression. */
    private const GROUP_SQL = [
        'course' => 'm.courseid',
        'activity' => 'm.cmid',
        'activitytype' => 'm.activitytype',
        'dayofweek' => 'm.dayofweek',
        'hourofday' => 'm.hourofday',
        'day' => '(m.hourstart - MOD(m.hourstart, 86400))',
        'none' => '0',
    ];

    /** @var string[] Allowed metrics. */
    public const METRICS = ['events', 'writes', 'active_learners', 'quiz_attempts', 'submissions', 'forum_posts'];

    /** @var array Values that models write for a filter or a comparison that is not needed. */
    private const NOTHING = [null, '', 'none', 'null', 'all', 'any', []];

    /** @var string[] Allowed groupings. */
    public const GROUPS = ['course', 'activity', 'activitytype', 'dayofweek', 'hourofday', 'day', 'none'];

    /** @var int Longest window. */
    public const MAX_DAYS = 365;

    /** @var int Most rows returned. */
    public const MAX_LIMIT = 50;

    /**
     * Validates a spec.
     *
     * @param array $spec Raw spec, e.g. from the model.
     * @return array{spec: array|null, errors: string[]}
     */
    public static function validate(array $spec): array {
        $errors = [];
        $allowed = ['metric', 'groupby', 'window', 'filters', 'compare', 'order', 'limit'];
        foreach (array_keys($spec) as $key) {
            if (!in_array($key, $allowed, true)) {
                $errors[] = get_string('nlproblemkey', 'local_aibridge', clean_param((string)$key, PARAM_ALPHANUMEXT));
            }
        }
        $metric = \local_aibridge\parser\json_repair::text($spec['metric'] ?? 'events');
        if (!in_array($metric, self::METRICS, true)) {
            $errors[] = get_string('nlproblemmetric', 'local_aibridge');
        }
        $groupby = \local_aibridge\parser\json_repair::text($spec['groupby'] ?? 'none');
        if (!in_array($groupby, self::GROUPS, true)) {
            $errors[] = get_string('nlproblemgroupby', 'local_aibridge');
        }
        $days = (int)(is_array($spec['window'] ?? null) ? ($spec['window']['days'] ?? 28) : ($spec['window'] ?? 28));
        if ($days < 1 || $days > self::MAX_DAYS) {
            $errors[] = get_string('nlproblemwindow', 'local_aibridge', self::MAX_DAYS);
        }
        $filters = [];
        foreach ((array)($spec['filters'] ?? []) as $key => $value) {
            if (in_array($value, self::NOTHING, true)) {
                continue;
            }
            if ($key === 'activitytype' && in_array($value, engagement::TYPES, true)) {
                $filters['activitytype'] = (string)$value;
            } else if (in_array($key, ['cmid', 'courseid'], true) && is_numeric($value) && (int)$value > 0) {
                $filters[$key] = (int)$value;
            } else {
                $errors[] = get_string('nlproblemfilter', 'local_aibridge', clean_param((string)$key, PARAM_ALPHANUMEXT));
            }
        }
        $spec['compare'] = in_array($spec['compare'] ?? null, self::NOTHING, true) ? null : $spec['compare'];
        $compare = $spec['compare'] === 'previous_window' ? 'previous_window' : null;
        if ($spec['compare'] !== null && $compare === null) {
            $errors[] = get_string('nlproblemcompare', 'local_aibridge');
        }
        $order = ($spec['order'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $limit = max(1, min(self::MAX_LIMIT, (int)($spec['limit'] ?? 10)));
        if ($errors) {
            return ['spec' => null, 'errors' => $errors];
        }
        return ['spec' => ['metric' => $metric, 'groupby' => $groupby, 'window' => ['days' => $days], 'filters' => $filters,
            'compare' => $compare, 'order' => $order, 'limit' => $limit], 'errors' => []];
    }

    /**
     * Runs a validated spec.
     *
     * @param array $spec From {@see self::validate()}.
     * @param int[] $courseids Courses the user may see; the query never leaves them.
     * @param int|null $now
     * @param int[]|null $userids Only these learners, null for all learners of the courses.
     * @return array{rows: array, suppressed: int, spec: array}
     */
    public static function run(array $spec, array $courseids, ?int $now = null, ?array $userids = null): array {
        $now ??= time();
        if (!empty($spec['filters']['courseid'])) {
            $courseids = array_values(array_intersect($courseids, [(int)$spec['filters']['courseid']]));
        }
        $to = intdiv($now, HOURSECS) * HOURSECS + HOURSECS;
        $from = $to - $spec['window']['days'] * DAYSECS;
        $rows = self::aggregate($spec, $courseids, $from, $to, $userids);
        if ($spec['compare'] === 'previous_window') {
            $previous = self::aggregate($spec, $courseids, $from - ($to - $from), $from, $userids);
            foreach ($rows as $key => &$row) {
                $before = $previous[$key]['value'] ?? null;
                $row['previous'] = $before;
                $row['change'] = ($before !== null && $before > 0 && $row['value'] !== null)
                    ? round(($row['value'] - $before) / $before, 3) : null;
            }
            unset($row);
        }
        $suppressed = count(array_filter($rows, static fn($r) => $r['value'] === null));
        $rows = array_values(array_filter($rows, static fn($r) => $r['value'] !== null));
        $sortkey = $spec['compare'] ? 'change' : 'value';
        usort($rows, static fn($a, $b) => $spec['order'] === 'asc' ? ($a[$sortkey] ?? 0) <=> ($b[$sortkey] ?? 0)
            : ($b[$sortkey] ?? 0) <=> ($a[$sortkey] ?? 0));
        return ['rows' => self::label(array_slice($rows, 0, $spec['limit']), $spec['groupby']), 'suppressed' => $suppressed,
            'spec' => $spec];
    }

    /**
     * Aggregates one window.
     *
     * @param array $spec
     * @param int[] $courseids
     * @param int $from
     * @param int $to
     * @param int[]|null $userids
     * @return array<string, array>
     */
    private static function aggregate(array $spec, array $courseids, int $from, int $to, ?array $userids): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        $group = self::GROUP_SQL[$spec['groupby']];
        $metric = self::METRIC_SQL[$spec['metric']];
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c');
        $where = "m.courseid $insql AND m.hourstart >= :from AND m.hourstart < :to";
        $params += ['from' => $from, 'to' => $to];
        if (!empty($spec['filters']['activitytype'])) {
            $where .= ' AND m.activitytype = :type';
            $params['type'] = $spec['filters']['activitytype'];
        }
        if (!empty($spec['filters']['cmid'])) {
            $where .= ' AND m.cmid = :cmid';
            $params['cmid'] = $spec['filters']['cmid'];
        }
        if ($userids !== null) {
            [$usersql, $userparams] = $DB->get_in_or_equal($userids ?: [0], SQL_PARAMS_NAMED, 'u');
            $where .= " AND m.userid $usersql";
            $params += $userparams;
        }
        // Only learners: teachers' own clicks would distort every engagement figure.
        $where .= " AND EXISTS (SELECT 1 FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
                                 JOIN {context} ctx ON ctx.instanceid = e.courseid AND ctx.contextlevel = :courselevel
                                 JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = ue.userid
                                 JOIN {role} r ON r.id = ra.roleid AND r.archetype = 'student'
                                WHERE ue.userid = m.userid AND e.courseid = m.courseid)";
        $params['courselevel'] = CONTEXT_COURSE;
        // A constant cannot be a GROUP BY term on every database. Without one, an empty window must still give no row.
        $grouping = $spec['groupby'] === 'none' ? 'HAVING COUNT(DISTINCT m.userid) > 0' : "GROUP BY {$group}";
        $sql = "SELECT {$group} AS groupkey, {$metric} AS value, COUNT(DISTINCT m.userid) AS learners
                  FROM {local_aibridge_metrics} m
                 WHERE $where
              {$grouping}";
        $k = config::int('mink');
        $out = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $value = (int)$row->learners < $k ? null : k_anonymity::noise((float)$row->value);
            $out[(string)$row->groupkey] = ['key' => (string)$row->groupkey, 'value' => $value === null ? null
                : round(max(0.0, $value), 1), 'learners' => (int)$row->learners >= $k ? (int)$row->learners : null];
        }
        return $out;
    }

    /**
     * Readable labels for group keys.
     *
     * @param array $rows
     * @param string $groupby
     * @return array
     */
    private static function label(array $rows, string $groupby): array {
        global $DB;
        $courses = $groupby === 'course'
            ? $DB->get_records_list('course', 'id', array_column($rows, 'key'), '', 'id, shortname') : [];
        foreach ($rows as &$row) {
            $key = $row['key'];
            $row['label'] = match ($groupby) {
                'course' => format_string((string)($courses[(int)$key]->shortname ?? ''), true, ['escape' => false]),
                'activity' => self::cm_name((int)$key),
                'dayofweek' => get_string(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday',
                    'sunday'][(int)$key] ?? 'monday', 'calendar'),
                'hourofday' => sprintf('%02d:00', (int)$key),
                // Days are counted in UTC. In a time zone west of it, the date would be the day before.
                'day' => userdate((int)$key, get_string('strftimedate', 'langconfig'), 'UTC'),
                'activitytype' => get_string('type_' . $key, 'local_aibridge'),
                default => get_string('total'),
            };
        }
        unset($row);
        return $rows;
    }

    /**
     * Name of a course module.
     *
     * @param int $cmid
     * @return string
     */
    private static function cm_name(int $cmid): string {
        if (!$cmid) {
            return get_string('coursewide', 'local_aibridge');
        }
        try {
            [$course, $cm] = get_course_and_cm_from_cmid($cmid);
            return $cm->uservisible ? $cm->get_formatted_name(['escape' => false]) : (string)$cmid;
        } catch (\moodle_exception $e) {
            return (string)$cmid;
        }
    }
}
