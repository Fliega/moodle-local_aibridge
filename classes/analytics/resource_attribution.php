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

use local_aibridge\privacy\k_anonymity;

/**
 * Which resources go together with better results.
 *
 * For each resource, the course grade share of learners who used it is compared with those who did not.
 * This is association, not cause: strong learners open more material. The page says so next to the chart,
 * and groups smaller than k are not shown.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class resource_attribution {
    /**
     * Uplift per resource.
     *
     * @param int $courseid
     * @param int $from
     * @param int $to
     * @param int[]|null $userids Only these learners, null for all.
     * @return array[]
     */
    public static function build(int $courseid, int $from, int $to, ?array $userids = null): array {
        global $DB;
        $learners = $userids ?? engagement::learners($courseid);
        $k = k_anonymity::minimum();
        if (count($learners) < 2 * $k) {
            return [];
        }
        $grades = self::course_grades($courseid, $learners);
        if (count($grades) < 2 * $k) {
            return [];
        }
        [$where, $params] = engagement::where($courseid, $from, $to, ['type' => 'resource']
            + ($userids === null ? [] : ['userids' => $userids]));
        $users = [];
        $rs = $DB->get_recordset_sql(
            "SELECT m.id, m.cmid, m.userid FROM {local_aibridge_metrics} m WHERE $where AND m.cmid > 0",
            $params
        );
        foreach ($rs as $row) {
            $users[(int)$row->cmid][(int)$row->userid] = true;
        }
        $rs->close();
        $modinfo = get_fast_modinfo($courseid);
        $out = [];
        foreach ($users as $cmid => $used) {
            if (!isset($modinfo->cms[$cmid])) {
                continue;
            }
            $with = array_intersect_key($grades, $used);
            $without = array_diff_key($grades, $used);
            if (count($with) < $k || count($without) < $k) {
                continue;
            }
            $a = array_sum($with) / count($with);
            $b = array_sum($without) / count($without);
            $out[] = ['cmid' => $cmid, 'name' => $modinfo->cms[$cmid]->get_formatted_name(['escape' => false]),
                'modname' => $modinfo->cms[$cmid]->modname, 'users' => count($with), 'nonusers' => count($without),
                'withgrade' => round($a, 3), 'withoutgrade' => round($b, 3), 'uplift' => round($a - $b, 3)];
        }
        usort($out, static fn($x, $y) => $y['uplift'] <=> $x['uplift']);
        return $out;
    }

    /**
     * Course grade share per learner.
     *
     * A course total has a maximum of its own for each learner, because work that is not marked yet may be left out.
     * A total with a formula has the maximum of the course.
     *
     * @param int $courseid
     * @param int[] $learners
     * @return array<int, float>
     */
    public static function course_grades(int $courseid, array $learners): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($learners, SQL_PARAMS_NAMED);
        $max = 'CASE WHEN gi.calculation IS NULL THEN g.rawgrademax ELSE gi.grademax END';
        $min = 'CASE WHEN gi.calculation IS NULL THEN g.rawgrademin ELSE gi.grademin END';
        $sql = "SELECT g.userid, (g.finalgrade - ($min)) / (($max) - ($min)) AS share
                  FROM {grade_items} gi
                  JOIN {grade_grades} g ON g.itemid = gi.id
                 WHERE gi.courseid = :courseid AND gi.itemtype = 'course' AND g.finalgrade IS NOT NULL
                   AND ($max) > ($min) AND g.userid $insql";
        $out = [];
        foreach ($DB->get_records_sql($sql, $params + ['courseid' => $courseid]) as $row) {
            $out[(int)$row->userid] = (float)$row->share;
        }
        return $out;
    }
}
