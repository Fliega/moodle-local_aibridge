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

use local_aibridge\local\actor;

/**
 * Common base of the plugin's events.
 *
 * {@see self::fire()} sets the actor through the same helper as the audit tables: cron, ad hoc tasks and CLI
 * are logged as user 0 with other.automatic set, never as the admin account they run under.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base extends \core\event\base {

    /**
     * Creates and triggers the event.
     *
     * @param int $contextid
     * @param int $objectid
     * @param array $other Ids and short codes only, never free text.
     * @param int $relateduserid
     * @return static
     */
    public static function fire(int $contextid, int $objectid = 0, array $other = [], int $relateduserid = 0): static {
        $actor = actor::id();
        $other['automatic'] = $actor === 0;
        $data = ['contextid' => $contextid, 'userid' => $actor, 'other' => $other];
        if ($objectid) {
            $data['objectid'] = $objectid;
        }
        if ($relateduserid) {
            $data['relateduserid'] = $relateduserid;
        }
        $event = static::create($data);
        $event->trigger();
        return $event;
    }

    /**
     * Who did it, for descriptions.
     *
     * @return string
     */
    protected function who(): string {
        return empty($this->other['automatic']) ? "The user with id '{$this->userid}'" : 'An automatic process';
    }

    /**
     * Keys that must be present in other.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return [];
    }

    /**
     * Validates the event data.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (static::required_other() as $key) {
            if (!array_key_exists($key, (array)$this->other)) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }

    /**
     * Plugin rows are not course data, so restore leaves the ids alone.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => static::table(), 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Nothing in other needs mapping.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }

    /**
     * Object table, or empty.
     *
     * @return string
     */
    protected static function table(): string {
        return '';
    }
}
