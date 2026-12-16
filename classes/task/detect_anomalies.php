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
 * Finds learners whose activity dropped sharply and raises engagement alerts.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class detect_anomalies extends \core\task\scheduled_task {

    /**
     * Name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskdetectanomalies', 'local_aibridge');
    }

    /**
     * Runs.
     *
     * @return void
     */
    public function execute() {
        if (!\local_aibridge\local\config::bool('pulseenabled')) {
            return;
        }
        $start = microtime(true);
        $stats = \local_aibridge\analytics\anomaly_detector::run_all();
        mtrace("local_aibridge: checked {$stats['courses']} course(s), {$stats['learners']} learner(s), raised " .
            "{$stats['alerts']} alert(s) in " . round(microtime(true) - $start, 1) . ' s');
    }
}
