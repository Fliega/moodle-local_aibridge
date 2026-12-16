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

namespace local_aibridge\task;

/**
 * Runs one background AI job.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class async_ai_job extends \core\task\adhoc_task {

    /**
     * Name shown in the task logs.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskasyncaijob', 'local_aibridge');
    }

    /**
     * Runs the job.
     *
     * @return void
     */
    public function execute() {
        $data = $this->get_custom_data();
        $start = microtime(true);
        \local_aibridge\local\jobs::run((int)($data->jobid ?? 0));
        mtrace('local_aibridge: job ' . (int)($data->jobid ?? 0) . ' finished in ' . round(microtime(true) - $start, 2) . ' s');
    }
}
