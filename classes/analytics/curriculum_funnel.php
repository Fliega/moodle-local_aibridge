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
 * Progression through a sequence of courses, e.g. MATH-101 to PHYS-102 to MECH-201.
 *
 * For each step: learners who started (were enrolled), who passed (course grade at or above the pass share,
 * or course completion), and how many of those started the next course. Counts below k are suppressed.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class curriculum_funnel {
    /**
     * The funnel.
     *
     * @param int[] $courseids In curriculum order.
     * @return array[] One step per course.
     */
    public static function build(array $courseids): array {
        $k = k_anonymity::minimum();
        $steps = [];
        $previouspassed = null;
        foreach (array_values($courseids) as $i => $courseid) {
            $course = get_course($courseid);
            $started = engagement::learners($courseid);
            $passed = self::passed($courseid, $started);
            $carried = $previouspassed === null ? null : count(array_intersect($previouspassed, $started));
            $steps[] = [
                'courseid' => $courseid,
                'shortname' => format_string($course->shortname, true, ['escape' => false]),
                'fullname' => format_string($course->fullname, true, ['escape' => false]),
                'started' => self::k(count($started), $k),
                'passed' => self::k(count($passed), $k),
                'passrate' => count($started) >= $k ? round(count($passed) / max(1, count($started)), 3) : null,
                'continued' => $carried === null ? null : self::k($carried, $k),
                'continuation' => ($carried === null || count($previouspassed) < $k) ? null
                    : round($carried / max(1, count($previouspassed)), 3),
                'position' => $i + 1,
            ];
            $previouspassed = $passed;
        }
        return $steps;
    }

    /**
     * Count, or null when below k.
     *
     * @param int $count
     * @param int $k
     * @return int|null
     */
    private static function k(int $count, int $k): ?int {
        return ($count > 0 && $count < $k) ? null : $count;
    }

    /**
     * Learners who passed a course.
     *
     * @param int $courseid
     * @param int[] $learners
     * @return int[]
     */
    public static function passed(int $courseid, array $learners): array {
        global $DB;
        if (!$learners) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($learners, SQL_PARAMS_NAMED);
        $share = max(0, min(100, config::int('funnelpassgrade'))) / 100;
        $sql = "SELECT g.userid
                  FROM {grade_items} gi
                  JOIN {grade_grades} g ON g.itemid = gi.id
                 WHERE gi.courseid = :courseid AND gi.itemtype = 'course' AND g.finalgrade IS NOT NULL
                   AND gi.grademax > gi.grademin
                   AND (g.finalgrade - gi.grademin) >= :share * (gi.grademax - gi.grademin) AND g.userid $insql
                 UNION
                SELECT cc.userid FROM {course_completions} cc
                 WHERE cc.course = :courseid2 AND cc.timecompleted IS NOT NULL AND cc.userid $insql";
        [$insql2, $params2] = $DB->get_in_or_equal($learners, SQL_PARAMS_NAMED, 'p2');
        $sql = str_replace("cc.userid $insql", "cc.userid $insql2", $sql);
        return array_map('intval', $DB->get_fieldset_sql($sql, $params + $params2 +
            ['courseid' => $courseid, 'courseid2' => $courseid, 'share' => $share]));
    }
}
