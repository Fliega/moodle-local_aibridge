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
        $cache = \cache::make('local_aibridge', 'dashboards');
        $key = sha1(json_encode([$courseid, $widget, $clean]));
        if (($hit = $cache->get($key)) !== false) {
            return $hit;
        }
        $to = intdiv(time(), HOURSECS) * HOURSECS + HOURSECS;
        $from = $to - $days * DAYSECS;
        $data = match ($widget) {
            'heatmap' => engagement::heatmap($courseid, $from, $to, $clean),
            'friction' => ['items' => engagement::friction($courseid, $from, $to, $clean)],
            'psychometrics' => self::psychometrics($courseid, $clean['quizid']),
            'attribution' => ['items' => resource_attribution::build($courseid, $from, $to)],
            'alerts' => ['items' => self::alerts($courseid)],
            default => self::summary($courseid, $from, $to, $clean),
        };
        $cache->set($key, $data);
        return $data;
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
    private static function summary(int $courseid, int $from, int $to, array $filters): array {
        global $DB;
        [$where, $params] = engagement::where($courseid, $from, $to, $filters);
        $row = $DB->get_record_sql("SELECT COUNT(DISTINCT m.userid) AS active, SUM(m.events) AS events, SUM(m.writes) AS writes
                                      FROM {local_aibridge_metrics} m WHERE $where", $params);
        $learners = count(engagement::learners($courseid, $filters['groupid']));
        $k = \local_aibridge\local\config::int('mink');
        $active = (int)($row->active ?? 0);
        return [
            'learners' => $learners,
            'active' => ($active > 0 && $active < $k) ? null : $active,
            'activeshare' => $learners >= $k && $active >= $k ? round($active / $learners, 3) : null,
            'events' => (int)($row->events ?? 0),
            'writes' => (int)($row->writes ?? 0),
            'openalerts' => $DB->count_records_select('local_aibridge_alerts', "courseid = ? AND status IN ('open', 'drafted')",
                [$courseid]),
        ];
    }

    /**
     * Quiz statistics; the first quiz of the course when none is chosen.
     *
     * @param int $courseid
     * @param int $quizid
     * @return array
     */
    private static function psychometrics(int $courseid, int $quizid): array {
        $modinfo = get_fast_modinfo($courseid);
        $quizzes = [];
        foreach ($modinfo->get_instances_of('quiz') as $cm) {
            if ($cm->uservisible) {
                $quizzes[(int)$cm->instance] = ['quizid' => (int)$cm->instance, 'cmid' => (int)$cm->id,
                    'name' => $cm->get_formatted_name()];
            }
        }
        if (!$quizzes) {
            return ['quizzes' => [], 'stats' => null];
        }
        $quizid = isset($quizzes[$quizid]) ? $quizid : (int)array_key_first($quizzes);
        $stats = psychometrics::quiz($quizid);
        $k = \local_aibridge\local\config::int('mink');
        if ($stats['attempts'] < $k) {
            $stats = ['attempts' => $stats['attempts'], 'toofew' => true, 'items' => []];
        } else {
            global $DB;
            foreach ($stats['items'] as &$item) {
                $item['name'] = format_string((string)$DB->get_field('question', 'name', ['id' => $item['questionid']]));
            }
            unset($item);
        }
        foreach ($quizzes as &$quiz) {
            $quiz['selected'] = $quiz['quizid'] === $quizid;
        }
        unset($quiz);
        return ['quizzes' => array_values($quizzes), 'quizid' => $quizid, 'cmid' => $quizzes[$quizid]['cmid'], 'stats' => $stats];
    }

    /**
     * Open alerts with the learner's name, for people allowed to act on them.
     *
     * @param int $courseid
     * @return array
     */
    private static function alerts(int $courseid): array {
        global $DB;
        $sql = "SELECT a.*, " . implode(', ', array_map(static fn($f) => 'u.' . $f, \core_user\fields::get_name_fields())) . "
                  FROM {local_aibridge_alerts} a
                  JOIN {user} u ON u.id = a.userid AND u.deleted = 0
                 WHERE a.courseid = ? AND a.status IN ('open', 'drafted')
              ORDER BY a.zscore ASC";
        $out = [];
        foreach ($DB->get_records_sql($sql, [$courseid], 0, 100) as $row) {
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
