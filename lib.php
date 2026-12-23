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

/**
 * Navigation callbacks of local_aibridge.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds CoursePulse and the AI studio to the course's "More" menu.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context_course $context
 * @return void
 */
function local_aibridge_extend_navigation_course(navigation_node $navigation, stdClass $course, context_course $context): void {
    if (has_capability('local/aibridge:viewcoursedashboard', $context) && \local_aibridge\local\config::bool('pulseenabled')) {
        $navigation->add(
            get_string('coursepulse', 'local_aibridge'),
            new moodle_url(
                '/local/aibridge/index.php',
                ['id' => $course->id]
            ),
            navigation_node::TYPE_SETTING,
            null,
            'local_aibridge_pulse',
            new pix_icon('i/report', '')
        );
    }
    if (has_capability('local/aibridge:generatecontent', $context) && \local_aibridge\local\config::bool('aienabled')) {
        $navigation->add(
            get_string('aistudio', 'local_aibridge'),
            new moodle_url(
                '/local/aibridge/generate.php',
                ['id' => $course->id]
            ),
            navigation_node::TYPE_SETTING,
            null,
            'local_aibridge_studio',
            new pix_icon('i/edit', '')
        );
    }
}

/**
 * Adds the institutional report to course category navigation.
 *
 * @param navigation_node $navigation
 * @param context_coursecat $context
 * @return void
 */
function local_aibridge_extend_navigation_category_settings(navigation_node $navigation, context_coursecat $context): void {
    if (has_capability('local/aibridge:viewinstitutionaldata', $context) && \local_aibridge\local\config::bool('pulseenabled')) {
        $navigation->add(
            get_string('institution', 'local_aibridge'),
            new moodle_url(
                '/local/aibridge/institution.php',
                ['contextid' => $context->id]
            ),
            navigation_node::TYPE_SETTING,
            null,
            'local_aibridge_institution',
            new pix_icon('i/report', '')
        );
    }
}
