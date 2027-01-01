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
 * CoursePulse course dashboard.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_aibridge\analytics\dashboard;
use local_aibridge\analytics\engagement;

$id = required_param('id', PARAM_INT);
$view = optional_param('view', 'overview', PARAM_ALPHA);
$course = get_course($id);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/aibridge:viewcoursedashboard', $context);

$url = new moodle_url('/local/aibridge/index.php', ['id' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('coursepulse', 'local_aibridge') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_secondary_active_tab('coursereports');

if (!\local_aibridge\local\config::bool('pulseenabled')) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('pulsedisabled', 'local_aibridge'), 'info');
    echo $OUTPUT->footer();
    die();
}

$groups = [];
if (groups_get_course_groupmode($course) != NOGROUPS) {
    // Groups without participation only carry messages, and their members may be hidden.
    $member = has_capability('moodle/site:accessallgroups', $context) ? 0 : (int)$USER->id;
    $all = groups_get_all_groups($course->id, $member, 0, 'g.*', false, true);
    foreach ($all as $group) {
        $groups[] = ['id' => (int)$group->id, 'name' => format_string($group->name, true, ['context' => $context,
            'escape' => false])];
    }
}
$cansend = has_capability('local/aibridge:sendnudges', $context);
$canai = has_capability('local/aibridge:useai', $context) && \local_aibridge\local\config::bool('aienabled');
$cangenerate = has_capability('local/aibridge:generatecontent', $context) && $canai;

$data = [
    'courseid' => (int)$course->id,
    'contextid' => (int)$context->id,
    'windows' => array_map(static fn($d) => ['days' => $d, 'label' => get_string('lastndays', 'local_aibridge', $d),
        'selected' => $d === 28], dashboard::WINDOWS),
    'types' => array_map(
        static fn($t) => ['value' => $t, 'label' => get_string('type_' . $t, 'local_aibridge')],
        engagement::TYPES
    ),
    'hasgroups' => !empty($groups),
    'groups' => $groups,
    'cansend' => $cansend,
    'canai' => $canai,
    'cangenerate' => $cangenerate,
    'mink' => \local_aibridge\privacy\k_anonymity::minimum(),
    'days' => array_map(
        static fn($d) => ['label' => get_string($d, 'calendar')],
        ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']
    ),
    'studiourl' => (new moodle_url('/local/aibridge/generate.php', ['id' => $course->id]))->out(false),
];

\local_aibridge\event\dashboard_viewed::fire($context->id, 0, ['view' => $view === 'alerts' ? 'alerts' : 'overview']);

$PAGE->requires->js_call_amd('local_aibridge/dashboard', 'init', [[
    'courseid' => (int)$course->id, 'contextid' => (int)$context->id, 'cansend' => $cansend, 'canai' => $canai,
    'cangenerate' => $cangenerate, 'view' => $view,
]]);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_aibridge/course_dashboard', $data);
echo $OUTPUT->footer();
