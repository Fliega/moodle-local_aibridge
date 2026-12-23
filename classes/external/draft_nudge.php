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
 * Queues an AI draft of a check-in message for an engagement alert.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class draft_nudge extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters(['alertid' => new external_value(PARAM_INT, 'Alert id')]);
    }

    /**
     * Queues the draft.
     *
     * @param int $alertid
     * @return array
     */
    public static function execute(int $alertid): array {
        global $DB;
        $params = self::validate_parameters(self::execute_parameters(), ['alertid' => $alertid]);
        $alert = $DB->get_record('local_aibridge_alerts', ['id' => $params['alertid']], '*', MUST_EXIST);
        $context = \context_course::instance((int)$alert->courseid);
        self::validate_context($context);
        require_capability('local/aibridge:sendnudges', $context);
        require_capability('local/aibridge:useai', $context);
        \local_aibridge\analytics\group_access::require_learner((int)$alert->courseid, (int)$alert->userid);
        if (!in_array($alert->status, ['open', 'drafted'], true)) {
            throw new \moodle_exception('erroralertclosed', 'local_aibridge');
        }
        return ['jobid' => \local_aibridge\local\jobs::queue('nudge', ['alertid' => (int)$alert->id], $context->id)];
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
