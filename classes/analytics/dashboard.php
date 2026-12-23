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

/**
 * Data of the course dashboard widgets, cached for a few minutes.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dashboard {
    /** @var string[] Widgets. */
    public const WIDGETS = ['summary', 'heatmap', 'friction', 'psychometrics', 'attribution', 'alerts'];

    /** @var int[] Windows a viewer can choose, in days. */
    public const WINDOWS = [7, 28, 90, 180];

    /**
     * Data of a widget.
     *
     * @param int $courseid
     * @param string $widget
     * @param array $filters days, type, groupid, cmid, quizid.
     * @return array
     */
    public static function data(int $courseid, string $widget, array $filters = []): array {
        if (!in_array($widget, self::WIDGETS, true)) {
            throw new \invalid_parameter_exception('widget');
        }
        $days = in_array((int)($filters['days'] ?? 28), self::WINDOWS, true) ? (int)$filters['days'] : 28;
        $clean = ['days' => $days, 'type' => (string)($filters['type'] ?? ''), 'groupid' => (int)($filters['groupid'] ?? 0),
            'cmid' => (int)($filters['cmid'] ?? 0), 'quizid' => (int)($filters['quizid'] ?? 0)];
        group_access::require_group($courseid, $clean['groupid']);
        $groups = group_access::groups($courseid);
        if ($widget === 'psychometrics') {
            return self::psychometrics($courseid, $clean['quizid'], $groups);
        }
        $data = self::remember([$courseid, $widget, $clean, $groups], fn() => self::build($courseid, $widget, $clean, $groups));
        if ($widget === 'friction' || $widget === 'attribution') {
            // The cached list is shared, so activities hidden from this viewer are taken out here.
            $modinfo = get_fast_modinfo($courseid);
            $data['items'] = array_values(array_filter($data['items'], static fn($item) =>
                isset($modinfo->cms[$item['cmid']]) && $modinfo->cms[$item['cmid']]->uservisible));
        }
        return $data;
    }

    /**
     * A cached value, built when it is missing.
     *
     * Everything the value depends on belongs into the key, including the groups the viewer is limited to.
     *
     * @param array $key
     * @param callable $build
     * @return array
     */
    private static function remember(array $key, callable $build): array {
        $cache = \cache::make('local_aibridge', 'dashboards');
        $hash = sha1(json_encode($key));
        $data = $cache->get($hash);
        if ($data === false) {
            $data = $build();
            $cache->set($hash, $data);
        }
        return $data;
    }

    /**
     * Computes a widget.
     *
     * @param int $courseid
     * @param string $widget
     * @param array $clean Checked filters.
     * @param int[]|null $groups Groups the viewer is limited to, null for no limit.
     * @return array
     */
    private static function build(int $courseid, string $widget, array $clean, ?array $groups): array {
        $days = $clean['days'];
        $learners = group_access::learners($courseid, $clean['groupid']);
        if ($learners !== null) {
            $clean['userids'] = $learners;
        }
        $to = intdiv(time(), HOURSECS) * HOURSECS + HOURSECS;
        $from = $to - $days * DAYSECS;
        return match ($widget) {
            'heatmap' => engagement::heatmap($courseid, $from, $to, $clean),
            'friction' => ['items' => engagement::friction($courseid, $from, $to, $clean)],
            'attribution' => ['items' => resource_attribution::build($courseid, $from, $to,
                $groups === null ? null : $learners)],
            'alerts' => ['items' => self::alerts($courseid, $groups)],
            default => self::summary($courseid, $from, $to, $clean, $groups),
        };
    }

    /**
     * Headline figures.
     *
     * @param int $courseid
     * @param int $from
     * @param int $to
     * @param array $filters
     * @param int[]|null $groups Groups the viewer is limited to, null for no limit.
     * @return array
     */
    private static function summary(int $courseid, int $from, int $to, array $filters, ?array $groups): array {
        global $DB;
        [$where, $params] = engagement::where($courseid, $from, $to, $filters);
        $row = $DB->get_record_sql("SELECT COUNT(DISTINCT m.userid) AS active, SUM(m.events) AS events, SUM(m.writes) AS writes
                                      FROM {local_aibridge_metrics} m WHERE $where", $params);
        $learners = count($filters['userids'] ?? engagement::learners($courseid));
        $k = \local_aibridge\local\config::int('mink');
        $active = (int)($row->active ?? 0);
        $toofew = $active > 0 && $active < $k;
        [$groupsql, $groupparams] = group_access::member_sql($groups, 'userid');
        return [
            'learners' => $learners,
            'active' => $toofew ? null : $active,
            'activeshare' => $learners >= $k && $active >= $k ? round($active / $learners, 3) : null,
            'events' => $toofew ? null : (int)($row->events ?? 0),
            'writes' => $toofew ? null : (int)($row->writes ?? 0),
            'openalerts' => $DB->count_records_select(
                'local_aibridge_alerts',
                "courseid = :courseid AND status IN ('open', 'drafted')" . $groupsql,
                ['courseid' => $courseid] + $groupparams
            ),
        ];
    }

    /**
     * Quiz statistics; the first quiz of the course when none is chosen.
     *
     * The list of quizzes depends on the viewer and is never cached, only the statistics of a quiz are.
     *
     * @param int $courseid
     * @param int $quizid
     * @param int[]|null $groups Groups the viewer is limited to, null for no limit.
     * @return array
     */
    private static function psychometrics(int $courseid, int $quizid, ?array $groups): array {
        $modinfo = get_fast_modinfo($courseid);
        $quizzes = [];
        foreach ($modinfo->get_instances_of('quiz') as $cm) {
            if ($cm->uservisible && has_capability('mod/quiz:viewreports', $cm->context)) {
                $quizzes[(int)$cm->instance] = ['quizid' => (int)$cm->instance, 'cmid' => (int)$cm->id,
                    'name' => $cm->get_formatted_name()];
            }
        }
        if (!$quizzes) {
            return ['quizzes' => [], 'stats' => null];
        }
        $quizid = isset($quizzes[$quizid]) ? $quizid : (int)array_key_first($quizzes);
        $stats = self::remember([$courseid, 'quizstats', $quizid, $groups], fn() => self::quiz_stats(
            $quizid,
            $groups === null ? null : group_access::learners($courseid)
        ));
        foreach ($quizzes as &$quiz) {
            $quiz['selected'] = $quiz['quizid'] === $quizid;
        }
        unset($quiz);
        return ['quizzes' => array_values($quizzes), 'quizid' => $quizid, 'cmid' => $quizzes[$quizid]['cmid'], 'stats' => $stats];
    }

    /**
     * Statistics of one quiz, or only the number of attempts when there are too few.
     *
     * @param int $quizid
     * @param int[]|null $userids Only attempts of these learners, null for all.
     * @return array
     */
    private static function quiz_stats(int $quizid, ?array $userids): array {
        global $DB;
        $stats = psychometrics::quiz($quizid, $userids);
        if ($stats['attempts'] < \local_aibridge\local\config::int('mink')) {
            return ['attempts' => $stats['attempts'], 'toofew' => true, 'items' => []];
        }
        foreach ($stats['items'] as &$item) {
            $item['name'] = format_string((string)$DB->get_field('question', 'name', ['id' => $item['questionid']]));
        }
        unset($item);
        return $stats;
    }

    /**
     * Open alerts with the learner's name, for people allowed to act on them.
     *
     * @param int $courseid
     * @param int[]|null $groups Groups the viewer is limited to, null for no limit.
     * @return array
     */
    private static function alerts(int $courseid, ?array $groups): array {
        global $DB;
        [$groupsql, $params] = group_access::member_sql($groups, 'a.userid');
        $sql = "SELECT a.*, " . implode(', ', array_map(static fn($f) => 'u.' . $f, \core_user\fields::get_name_fields())) . "
                  FROM {local_aibridge_alerts} a
                  JOIN {user} u ON u.id = a.userid AND u.deleted = 0
                 WHERE a.courseid = :courseid AND a.status IN ('open', 'drafted') $groupsql
              ORDER BY a.zscore ASC";
        $out = [];
        foreach ($DB->get_records_sql($sql, ['courseid' => $courseid] + $params, 0, 100) as $row) {
            $out[] = ['id' => (int)$row->id, 'userid' => (int)$row->userid, 'fullname' => fullname($row),
                'tier' => $row->tier, 'zscore' => (float)$row->zscore, 'baseline' => (float)$row->baseline,
                'recent' => (float)$row->recent, 'status' => $row->status, 'draft' => (string)$row->draft,
                'since' => userdate((int)$row->timecreated, get_string('strftimedatetimeshort', 'langconfig'))];
        }
        return $out;
    }

    /**
     * Drops cached widgets after a change, e.g. an alert was answered.
     *
     * @return void
     */
    public static function invalidate(): void {
        \cache::make('local_aibridge', 'dashboards')->purge();
    }
}
