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

namespace local_aibridge\local;

use local_aibridge\parser\gift_parser;
use local_aibridge\parser\moodle_xml_parser;
use local_aibridge\parser\rubric_parser;

/**
 * Saves reviewed AI drafts into Moodle: questions into the question bank, rubrics into an assignment.
 *
 * Questions go through core's own Moodle XML importer, so every rule of the question bank applies.
 * Rubrics are saved as drafts in the rubric editor, never as ready, so the teacher always confirms them.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class studio {
    /**
     * Imports reviewed questions into the course's default question bank.
     *
     * @param \stdClass $course
     * @param string $text Reviewed Moodle XML or GIFT.
     * @param string $format 'xml' or 'gift'.
     * @param int $auditid Audit row of the draft, 0 if none.
     * @param string $draft The unedited draft, for the edit ratio.
     * @return array{imported: int, errors: string[], categoryurl: string}
     */
    public static function import_questions(\stdClass $course, string $text, string $format, int $auditid, string $draft): array {
        global $CFG;
        require_once($CFG->libdir . '/questionlib.php');
        require_once($CFG->dirroot . '/question/format.php');
        require_once($CFG->dirroot . '/question/format/xml/format.php');

        // Parse and rewrite: the importer only ever sees canonical XML of validated questions.
        $parsed = $format === 'gift' ? gift_parser::parse($text) : moodle_xml_parser::parse($text);
        if (!$parsed['questions']) {
            return ['imported' => 0, 'errors' => $parsed['errors'] ?: [get_string('errornoquestions', 'local_aibridge')],
                'categoryurl' => ''];
        }
        $cm = \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true);
        $bankcontext = \context_module::instance($cm->id);
        require_capability('moodle/question:add', $bankcontext);
        $category = question_get_default_category($bankcontext->id, true);

        $file = make_request_directory() . '/aibridge.xml';
        file_put_contents($file, moodle_xml_parser::write($parsed['questions']));
        $importer = new \qformat_xml();
        $importer->setCategory($category);
        $importer->setContexts((new \core_question\local\bank\question_edit_contexts($bankcontext))->all());
        $importer->setCourse($course);
        $importer->setFilename($file);
        $importer->setRealfilename('aibridge.xml');
        $importer->setMatchgrades('nearest');
        $importer->setCatfromfile(false);
        $importer->setContextfromfile(false);
        $importer->setStoponerror(false);
        $importer->set_display_progress(false);
        // The importer prints notifications; they are not wanted inside our page.
        ob_start();
        try {
            $ok = $importer->importpreprocess() && $importer->importprocess() && $importer->importpostprocess();
        } finally {
            ob_end_clean();
        }
        $imported = $ok ? count($importer->questionids) : 0;
        if ($auditid && $imported) {
            $ratio = audit::saved($auditid, $draft, $text);
            \local_aibridge\event\ai_draft_saved::fire(
                \context_course::instance($course->id)->id,
                $auditid,
                ['purpose' => $format === 'gift' ? 'gift' : 'quiz_xml', 'items' => $imported, 'editratio' => $ratio]
            );
        }
        $url = new \moodle_url('/question/edit.php', ['cmid' => $cm->id, 'cat' => $category->id . ',' . $category->contextid]);
        return ['imported' => $imported, 'errors' => $parsed['errors'], 'categoryurl' => $url->out(false)];
    }

    /**
     * Saves a reviewed rubric as a draft rubric of an assignment.
     *
     * @param \cm_info $cm Assignment.
     * @param string $json Reviewed rubric JSON.
     * @param string $name Rubric name.
     * @param int $auditid
     * @param string $draft
     * @return \moodle_url Rubric editor of the assignment.
     */
    public static function save_rubric(\cm_info $cm, string $json, string $name, int $auditid, string $draft): \moodle_url {
        global $CFG;
        require_once($CFG->dirroot . '/grade/grading/lib.php');
        if ($cm->modname !== 'assign') {
            throw new \moodle_exception('errornotassign', 'local_aibridge');
        }
        $context = \context_module::instance($cm->id);
        require_capability('moodle/grade:managegradingforms', $context);
        $parsed = rubric_parser::parse($json);
        if (!$parsed['criteria']) {
            throw new \moodle_exception('errorrubricinvalid', 'local_aibridge');
        }
        $manager = get_grading_manager($context, 'mod_assign', 'submissions');
        $current = $manager->get_active_method();
        if ($current && $current !== 'rubric') {
            throw new \moodle_exception('errorothergradingmethod', 'local_aibridge');
        }
        $manager->set_active_method('rubric');
        $controller = $manager->get_controller('rubric');
        if ($controller->is_form_defined()) {
            // Never replace a rubric that may already be in use.
            throw new \moodle_exception('errorrubricexists', 'local_aibridge');
        }
        $definition = (object)[
            'name' => \core_text::substr(trim($name) ?: get_string('airubric', 'local_aibridge'), 0, 255),
            'description_editor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'status' => \gradingform_controller::DEFINITION_STATUS_DRAFT,
            'rubric' => ['criteria' => rubric_parser::to_definition($parsed['criteria'])],
        ];
        $controller->update_definition($definition);
        if ($auditid) {
            $ratio = audit::saved($auditid, $draft, $json);
            \local_aibridge\event\ai_draft_saved::fire(
                $context->id,
                $auditid,
                ['purpose' => 'rubric', 'items' => count($parsed['criteria']), 'editratio' => $ratio]
            );
        }
        return new \moodle_url('/grade/grading/form/rubric/edit.php', ['areaid' => $manager->get_areaid()]);
    }
}
