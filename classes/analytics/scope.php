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
 * Courses a user may analyse from a context, with the capability checks.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scope {
    /** @var int Most courses in one institutional query. */
    public const MAX_COURSES = 2000;

    /**
     * Course ids for a course, category or system context.
     *
     * @param \context $context
     * @return int[]
     * @throws \required_capability_exception
     */
    public static function courses(\context $context): array {
        global $DB;
        if ($context instanceof \context_course) {
            require_capability('local/aibridge:viewcoursedashboard', $context);
            return [(int)$context->instanceid];
        }
        if ($context instanceof \context_coursecat) {
            require_capability('local/aibridge:viewinstitutionaldata', $context);
            $path = $DB->get_field('course_categories', 'path', ['id' => $context->instanceid], MUST_EXIST);
            $sql = "SELECT c.id FROM {course} c JOIN {course_categories} cc ON cc.id = c.category
                     WHERE cc.id = :id OR " . $DB->sql_like('cc.path', ':path');
            return array_slice(array_map('intval', $DB->get_fieldset_sql($sql, ['id' => $context->instanceid,
                'path' => $path . '/%'])), 0, self::MAX_COURSES);
        }
        if ($context instanceof \context_system) {
            require_capability('local/aibridge:viewinstitutionaldata', $context);
            return array_slice(
                array_map('intval', $DB->get_fieldset_select('course', 'id', 'id <> ?', [SITEID])),
                0,
                self::MAX_COURSES
            );
        }
        throw new \invalid_parameter_exception('context');
    }
}
