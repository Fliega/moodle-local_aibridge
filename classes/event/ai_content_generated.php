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
 * Event: ai content generated.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ai_content_generated extends base {
    /**
     * Init.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_aibridge_audit';
    }

    /**
     * Name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventaicontentgenerated', 'local_aibridge');
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description() {
        return "{$this->who()} asked the AI backend for '{$this->other['purpose']}' (mode '{$this->other['mode']}', provider " .
            "'{$this->other['provider']}', cached {$this->other['cached']}, status '{$this->other['status']}'). Audit id " .
            "'{$this->objectid}'.";
    }

    /**
     * URL.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/local/aibridge/audit.php', ['contextid' => $this->contextid]);
    }

    /**
     * Keys that must be present in other.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return ['purpose', 'mode', 'provider', 'cached', 'status'];
    }

    /**
     * Object table.
     *
     * @return string
     */
    protected static function table(): string {
        return 'local_aibridge_audit';
    }
}
