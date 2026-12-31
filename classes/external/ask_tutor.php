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
 * Lets a learner ask the course tutor, in Socratic or hint mode, grounded in an activity.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ask_tutor extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Activity the question is about'),
            'question' => new external_value(PARAM_RAW, 'The question'),
            'mode' => new external_value(PARAM_ALPHAEXT, 'socratic_tutor or hint_only', VALUE_DEFAULT, 'socratic_tutor'),
        ]);
    }

    /**
     * Answers.
     *
     * @param int $cmid
     * @param string $question
     * @param string $mode
     * @return array
     */
    public static function execute(int $cmid, string $question, string $mode = 'socratic_tutor'): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), compact('cmid', 'question', 'mode'));
        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid']);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('local/aibridge:useai', $context);
        if (!\local_aibridge\local\config::bool('tutorenabled')) {
            throw new \moodle_exception('errortutordisabled', 'local_aibridge');
        }
        if (trim($params['question']) === '') {
            throw new \moodle_exception('required');
        }
        $mode = in_array(
            $params['mode'],
            [\local_aibridge\guardrails\modes::SOCRATIC, \local_aibridge\guardrails\modes::HINT],
            true
        ) ? $params['mode'] : \local_aibridge\guardrails\modes::SOCRATIC;
        // Quizzes in progress get no tutor: the tutor must never become an exam aid.
        if ($cm->modname === 'quiz') {
            throw new \moodle_exception('errortutorquiz', 'local_aibridge');
        }
        $source = in_array($cm->modname, \local_aibridge\context\extractor::SUPPORTED, true) && $cm->modname !== 'forum'
            ? \local_aibridge\context\extractor::from_cm($cm) : '';
        // The model can take a minute. Other pages of this person must not wait for it.
        \core\session\manager::write_close();
        $call = \local_aibridge\client\router::run(
            \local_aibridge\local\prompts::tutor(
                \core_text::substr(trim($params['question']), 0, 1000),
                $source ? [$source] : [],
                $mode,
                $context->id
            ),
            ['scrubcontext' => \context_course::instance($course->id), 'verbatim' => true,
            'secrets' => \local_aibridge\context\solutions::from_cm($cm, (int)$USER->id),
            'nocache' => in_array(
                $cm->modname,
                \local_aibridge\context\extractor::PERSONAL,
                true
            )]
        );
        return ['answer' => $call['text'], 'status' => $call['status'], 'disclosure' => get_string(
            'aidisclosure',
            'local_aibridge',
            s(\local_aibridge\client\router::label($call['provider'], $call['model']))
        )];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'answer' => new external_value(PARAM_RAW, 'Tutor reply'),
            'status' => new external_value(PARAM_ALPHA, 'ok or rejected'),
            'disclosure' => new external_value(PARAM_TEXT, 'AI disclosure text'),
        ]);
    }
}
