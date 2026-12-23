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

namespace local_aibridge\event;

/**
 * Event: events moved to the dead-letter queue.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class events_deadlettered extends base {
    /**
     * Init.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventeventsdeadlettered', 'local_aibridge');
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description() {
        return "{$this->who()} moved {$this->other['count']} event(s) to the dead-letter queue after {$this->other['retries']} " .
            "failed deliveries.";
    }

    /**
     * URL.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/local/aibridge/lakehouse.php', ['view' => 'dlq']);
    }

    /**
     * Keys that must be present in other.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return ['count', 'retries'];
    }
}
