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

/**
 * Behat data generator for local_aibridge.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_aibridge_generator extends behat_generator_base {

    /**
     * Entities the generator creates.
     *
     * @return array
     */
    protected function get_creatable_entities(): array {
        return [
            'alerts' => [
                'singular' => 'alert',
                'datagenerator' => 'alerts_for_behat',
                'required' => ['course', 'user'],
                'switchids' => ['course' => 'courseid', 'user' => 'userid'],
            ],
            'metrics' => [
                'singular' => 'metric',
                'datagenerator' => 'metric',
                'required' => ['course', 'user'],
                'switchids' => ['course' => 'courseid', 'user' => 'userid'],
            ],
        ];
    }
}
