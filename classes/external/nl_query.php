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
 * Answers an analytics question in plain language through a validated query spec.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class nl_query extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'contextid' => new external_value(PARAM_INT, 'Course or category context'),
            'question' => new external_value(PARAM_RAW, 'The question'),
        ]);
    }

    /**
     * Translates and runs the question.
     *
     * @param int $contextid
     * @param string $question
     * @return array
     */
    public static function execute(int $contextid, string $question): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('contextid', 'question'));
        $context = \context::instance_by_id($params['contextid']);
        self::validate_context($context);
        $courseids = \local_aibridge\analytics\scope::courses($context);
        require_capability('local/aibridge:useai', $context);
        $learners = $context instanceof \context_course
            ? \local_aibridge\analytics\group_access::learners((int)$context->instanceid) : null;
        $question = \core_text::substr(trim($params['question']), 0, 500);
        if ($question === '') {
            throw new \invalid_parameter_exception('question');
        }
        // The model can take a minute. Other pages of this person must not wait for it.
        \core\session\manager::write_close();
        $call = \local_aibridge\client\router::run(\local_aibridge\local\prompts::nl_query($question, $context->id), [
            'scrubcontext' => $context,
            // Categories and the site have no list of participants, so the question decides whose names are looked up.
            'people' => $context instanceof \context_course ? [] : \local_aibridge\privacy\name_finder::people($question),
            'verbatim' => true,
        ]);
        $raw = \local_aibridge\parser\json_repair::decode($call['raw']) ?? [];
        $checked = \local_aibridge\analytics\nl_query_builder::validate($raw);
        if (!$checked['spec']) {
            \local_aibridge\cache\semantic_cache::forget($call['hash']);
            $shown = \local_aibridge\parser\json_repair::decode($call['text']) ?? [];
            return ['spec' => json_encode($shown), 'rows' => '[]', 'suppressed' => 0, 'errors' => $checked['errors']];
        }
        $result = \local_aibridge\analytics\nl_query_builder::run($checked['spec'], $courseids, null, $learners);
        \local_aibridge\event\analytics_queried::fire($context->id, 0, ['metric' => $checked['spec']['metric'],
            'groupby' => $checked['spec']['groupby']]);
        return ['spec' => json_encode($result['spec']), 'rows' => json_encode($result['rows'], JSON_UNESCAPED_UNICODE),
            'suppressed' => $result['suppressed'], 'errors' => []];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'spec' => new external_value(PARAM_RAW, 'The query spec as JSON, shown so the user can check it'),
            'rows' => new external_value(PARAM_RAW, 'Result rows as JSON'),
            'suppressed' => new external_value(PARAM_INT, 'Groups hidden by k-anonymity'),
            'errors' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Validation error')),
        ]);
    }
}
