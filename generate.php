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
 * AI studio: drafts quiz questions, rubrics and summaries from course material for teachers to review.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_aibridge\local\studio;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$course = get_course($id);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/aibridge:generatecontent', $context);

$url = new moodle_url('/local/aibridge/generate.php', ['id' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('aistudio', 'local_aibridge') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));

if (!\local_aibridge\local\config::bool('aienabled')) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('aidisabled', 'local_aibridge'), 'info');
    echo $OUTPUT->footer();
    die();
}

if ($action !== '') {
    require_sesskey();
    $job = \local_aibridge\local\jobs::get_own(required_param('jobid', PARAM_INT));
    if ((int)$job->contextid !== (int)$context->id || $job->status !== 'done') {
        throw new moodle_exception('errorjobmismatch', 'local_aibridge');
    }
    $result = json_decode((string)$job->result, true) ?: [];
    $text = required_param('text', PARAM_RAW);
    if ($action === 'import') {
        $format = optional_param('format', 'xml', PARAM_ALPHA) === 'gift' ? 'gift' : 'xml';
        $draft = $format === 'gift' ? (string)($result['gift'] ?? '') : (string)($result['xml'] ?? '');
        $imported = studio::import_questions($course, $text, $format, (int)($result['auditid'] ?? 0), $draft);
        if ($imported['imported']) {
            redirect(new moodle_url($imported['categoryurl']), get_string(
                'questionsimported',
                'local_aibridge',
                $imported['imported']
            ), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        redirect(
            $url,
            get_string('questionsnotimported', 'local_aibridge', s(implode('; ', $imported['errors']))),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if ($action === 'rubric') {
        [, $cm] = get_course_and_cm_from_cmid(required_param('cmid', PARAM_INT), 'assign', $course->id);
        $editor = studio::save_rubric(
            $cm,
            $text,
            optional_param('name', '', PARAM_TEXT),
            (int)($result['auditid'] ?? 0),
            json_encode(['criteria' => $result['criteria'] ?? []])
        );
        redirect($editor, get_string('rubricsaved', 'local_aibridge'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    throw new moodle_exception('invalidaction', 'error');
}

$modinfo = get_fast_modinfo($course);
$sources = [];
$assignments = [];
foreach ($modinfo->get_cms() as $cm) {
    if (!$cm->uservisible || $cm->deletioninprogress) {
        continue;
    }
    if (in_array($cm->modname, \local_aibridge\context\extractor::SUPPORTED, true)) {
        $sources[] = ['cmid' => (int)$cm->id, 'name' => $cm->get_formatted_name(['escape' => false]),
            'type' => get_string('modulename', $cm->modname)];
    }
    if ($cm->modname === 'assign' && has_capability('moodle/grade:managegradingforms', context_module::instance($cm->id))) {
        $assignments[] = ['cmid' => (int)$cm->id, 'name' => $cm->get_formatted_name(['escape' => false])];
    }
}

$PAGE->requires->js_call_amd('local_aibridge/studio', 'init', [(int)$course->id]);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_aibridge/studio', [
    'courseid' => (int)$course->id,
    'sesskey' => sesskey(),
    'actionurl' => $url->out(false),
    'hassources' => !empty($sources),
    'sources' => $sources,
    'hasassignments' => !empty($assignments),
    'assignments' => $assignments,
    'canimport' => has_capability('moodle/question:add', $context),
    'provider' => get_string('backend_' . \local_aibridge\local\config::str('backend'), 'local_aibridge'),
]);
echo $OUTPUT->footer();
