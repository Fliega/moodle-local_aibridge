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
 * State and result of a background AI job of the current user.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_job extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters(['jobid' => new external_value(PARAM_INT, 'Job id')]);
    }

    /**
     * The job.
     *
     * @param int $jobid
     * @return array
     */
    public static function execute(int $jobid): array {
        $params = self::validate_parameters(self::execute_parameters(), ['jobid' => $jobid]);
        $job = \local_aibridge\local\jobs::get_own($params['jobid']);
        $context = \context::instance_by_id((int)$job->contextid);
        self::validate_context($context);
        return ['status' => (string)$job->status, 'purpose' => (string)$job->purpose,
            'result' => $job->status === 'done' ? (string)$job->result : '',
            'error' => $job->status === 'failed' ? (string)$job->error : ''];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'queued, running, done or failed'),
            'purpose' => new external_value(PARAM_ALPHAEXT, 'Purpose'),
            'result' => new external_value(PARAM_RAW, 'JSON result when done'),
            'error' => new external_value(PARAM_TEXT, 'Error when failed'),
        ]);
    }
}
