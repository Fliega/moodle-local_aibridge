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

/**
 * Install steps for local_aibridge.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Generates the per-site secrets used for pseudonyms and the Kafka consumer group.
 *
 * @return bool
 */
function xmldb_local_aibridge_install() {
    global $CFG;
    set_config('pseudonymsalt', random_string(48), 'local_aibridge');
    $host = (string)(parse_url($CFG->wwwroot, PHP_URL_HOST) ?: 'moodle');
    set_config('siteidentifier', substr(preg_replace('/[^a-z0-9]/', '', strtolower($host)) ?: 'moodle', 0, 20), 'local_aibridge');
    return true;
}
