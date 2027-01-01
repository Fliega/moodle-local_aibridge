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
 * Which groups and learners of a course a teacher may see.
 *
 * In a course with separate groups, people without access to all groups work with the learners of their own
 * groups only. That holds for names as well as for aggregated figures.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_access {
    /**
     * Groups a user is limited to.
     *
     * @param int $courseid
     * @param int $userid 0 for the current user.
     * @return int[]|null Null when the user may see everybody in the course.
     */
    public static function groups(int $courseid, int $userid = 0): ?array {
        global $USER;
        $userid = $userid ?: (int)$USER->id;
        if (
            groups_get_course_groupmode(get_course($courseid)) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', \context_course::instance($courseid), $userid)
        ) {
            return null;
        }
        // Groups without participation only carry messages. They separate nobody, so they give no access either.
        $groups = array_map('intval', array_keys(groups_get_all_groups($courseid, $userid, 0, 'g.id', false, true)));
        sort($groups);
        return $groups;
    }

    /**
     * Throws when the current user may not look at a group.
     *
     * @param int $courseid
     * @param int $groupid 0 means no particular group and is always accepted.
     * @return void
     * @throws \required_capability_exception
     */
    public static function require_group(int $courseid, int $groupid): void {
        $groups = self::groups($courseid);
        if ($groupid && $groups !== null && !in_array($groupid, $groups, true)) {
            self::refuse($courseid);
        }
    }

    /**
     * Learners the current user may see, optionally of one group.
     *
     * @param int $courseid
     * @param int $groupid
     * @return int[]|null Null when there is no limit.
     * @throws \required_capability_exception
     */
    public static function learners(int $courseid, int $groupid = 0): ?array {
        self::require_group($courseid, $groupid);
        $groups = $groupid ? [$groupid] : self::groups($courseid);
        if ($groups === null) {
            return null;
        }
        $learners = [];
        foreach ($groups as $id) {
            $learners += array_fill_keys(engagement::learners($courseid, $id), true);
        }
        return array_keys($learners);
    }

    /**
     * SQL condition that keeps the rows of people in the given groups.
     *
     * @param int[]|null $groups From {@see self::groups()}.
     * @param string $column Column with the user id.
     * @return array{0: string, 1: array} Condition starting with AND, or empty, and named parameters.
     */
    public static function member_sql(?array $groups, string $column): array {
        global $DB;
        if ($groups === null) {
            return ['', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($groups ?: [0], SQL_PARAMS_NAMED, 'grp');
        return [" AND $column IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid $insql)", $params];
    }

    /**
     * Throws when a learner is outside the groups of a user.
     *
     * @param int $courseid
     * @param int $learnerid
     * @param int $userid 0 for the current user.
     * @return void
     * @throws \required_capability_exception
     */
    public static function require_learner(int $courseid, int $learnerid, int $userid = 0): void {
        global $DB;
        $groups = self::groups($courseid, $userid);
        if ($groups === null) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($groups ?: [0], SQL_PARAMS_NAMED);
        if (
            !$DB->record_exists_select(
                'groups_members',
                "userid = :learner AND groupid $insql",
                ['learner' => $learnerid] + $params
            )
        ) {
            self::refuse($courseid);
        }
    }

    /**
     * The exception for people without access to all groups.
     *
     * @param int $courseid
     * @return never
     * @throws \required_capability_exception
     */
    private static function refuse(int $courseid): never {
        throw new \required_capability_exception(
            \context_course::instance($courseid),
            'moodle/site:accessallgroups',
            'nopermissions',
            ''
        );
    }
}
