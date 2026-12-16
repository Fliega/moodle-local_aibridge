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

namespace local_aibridge\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Data of one CoursePulse dashboard widget.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class query_analytics extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'widget' => new external_value(PARAM_ALPHA, 'summary, heatmap, friction, psychometrics, attribution or alerts'),
            'days' => new external_value(PARAM_INT, 'Window in days', VALUE_DEFAULT, 28),
            'type' => new external_value(PARAM_ALPHANUM, 'Activity type filter', VALUE_DEFAULT, ''),
            'groupid' => new external_value(PARAM_INT, 'Group filter', VALUE_DEFAULT, 0),
            'quizid' => new external_value(PARAM_INT, 'Quiz for psychometrics', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * The data.
     *
     * @param int $courseid
     * @param string $widget
     * @param int $days
     * @param string $type
     * @param int $groupid
     * @param int $quizid
     * @return array
     */
    public static function execute(int $courseid, string $widget, int $days = 28, string $type = '', int $groupid = 0,
            int $quizid = 0): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('courseid', 'widget', 'days', 'type',
            'groupid', 'quizid'));
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/aibridge:viewcoursedashboard', $context);
        if ($params['widget'] === 'alerts') {
            require_capability('local/aibridge:sendnudges', $context);
        }
        if ($params['groupid']) {
            $course = get_course($params['courseid']);
            if (groups_get_course_groupmode($course) == SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context)
                    && !groups_is_member($params['groupid'])) {
                throw new \required_capability_exception($context, 'moodle/site:accessallgroups', 'nopermissions', '');
            }
        }
        $data = \local_aibridge\analytics\dashboard::data($params['courseid'], $params['widget'], $params);
        return ['data' => json_encode($data, JSON_UNESCAPED_UNICODE)];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['data' => new external_value(PARAM_RAW, 'Widget data as JSON')]);
    }
}
