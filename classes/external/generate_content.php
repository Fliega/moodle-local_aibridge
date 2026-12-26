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
 * Queues an AI draft for a teacher.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_content extends external_api {
    /** @var string[] Purposes teachers can start here. */
    public const PURPOSES = ['quiz_xml', 'gift', 'rubric', 'distractors', 'summary'];

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'purpose' => new external_value(PARAM_ALPHAEXT, 'quiz_xml, gift, rubric, distractors or summary'),
            'cmid' => new external_value(PARAM_INT, 'Activity to use as source, 0 for none', VALUE_DEFAULT, 0),
            'text' => new external_value(PARAM_RAW, 'Pasted source text', VALUE_DEFAULT, ''),
            'topic' => new external_value(PARAM_RAW, 'Topic or category name', VALUE_DEFAULT, ''),
            'count' => new external_value(PARAM_INT, 'Number of questions', VALUE_DEFAULT, 5),
            'questionid' => new external_value(PARAM_INT, 'Question for distractor repair', VALUE_DEFAULT, 0),
            'weak' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Answer id'),
                'Weak options',
                VALUE_DEFAULT,
                []
            ),
        ]);
    }

    /**
     * Queues the job.
     *
     * @param int $courseid
     * @param string $purpose
     * @param int $cmid
     * @param string $text
     * @param string $topic
     * @param int $count
     * @param int $questionid
     * @param int[] $weak
     * @return array
     */
    public static function execute(
        int $courseid,
        string $purpose,
        int $cmid = 0,
        string $text = '',
        string $topic = '',
        int $count = 5,
        int $questionid = 0,
        array $weak = []
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'courseid',
            'purpose',
            'cmid',
            'text',
            'topic',
            'count',
            'questionid',
            'weak'
        ));
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/aibridge:generatecontent', $context);
        if (!in_array($params['purpose'], self::PURPOSES, true)) {
            throw new \invalid_parameter_exception('purpose');
        }
        if (trim($params['text']) === '' && !$params['cmid'] && $params['purpose'] !== 'distractors') {
            throw new \moodle_exception('errornosource', 'local_aibridge');
        }
        if ($params['cmid']) {
            // Throws when the activity is not in this course.
            get_course_and_cm_from_cmid($params['cmid'], '', $params['courseid']);
        }
        if ($params['purpose'] === 'distractors') {
            \local_aibridge\local\jobs::require_question($params['questionid']);
        }
        $jobid = \local_aibridge\local\jobs::queue($params['purpose'], [
            'cmid' => $params['cmid'], 'text' => \core_text::substr($params['text'], 0, 100000),
            'topic' => \core_text::substr(\local_aibridge\local\plain::strip($params['topic']), 0, 255),
            'count' => max(1, min(20, $params['count'])), 'questionid' => $params['questionid'], 'weak' => $params['weak'],
        ], $context->id);
        return ['jobid' => $jobid];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['jobid' => new external_value(PARAM_INT, 'Job id')]);
    }
}
