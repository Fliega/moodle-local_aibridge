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

use local_aibridge\local\config;

/**
 * Aggregates and delivers CoursePulse events from the outbox.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dispatch_outbox extends \core\task\scheduled_task {

    /**
     * Name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskdispatchoutbox', 'local_aibridge');
    }

    /**
     * Runs batches for up to 50 seconds, so one run keeps up with busy sites without overlapping the next.
     *
     * @return void
     */
    public function execute() {
        if (!config::bool('pulseenabled')) {
            mtrace('local_aibridge: CoursePulse is disabled');
            return;
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_aibridge')->get_lock('dispatcher', 0);
        if (!$lock) {
            mtrace('local_aibridge: dispatcher already running');
            return;
        }
        $total = ['aggregated' => 0, 'sent' => 0, 'failed' => 0, 'dlq' => 0, 'mode' => ''];
        $deadline = microtime(true) + 50;
        try {
            do {
                $stats = \local_aibridge\streaming\dispatcher::run();
                foreach (['aggregated', 'sent', 'failed', 'dlq'] as $key) {
                    $total[$key] += $stats[$key];
                }
                $total['mode'] = $stats['mode'];
                $busy = $stats['aggregated'] + $stats['sent'] > 0 && !$stats['failed'];
            } while ($busy && microtime(true) < $deadline);
        } finally {
            $lock->release();
        }
        mtrace("local_aibridge: aggregated {$total['aggregated']}, sent {$total['sent']}, failed {$total['failed']}, " .
            "dead-lettered {$total['dlq']} ({$total['mode']} mode)");
    }
}
