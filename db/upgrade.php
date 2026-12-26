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
 * Upgrade steps for local_aibridge.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_aibridge_upgrade($oldversion) {
    global $DB;

    // Automatically generated Moodle v5.0.0 release upgrade line.
    // Put any upgrade step following this.

    if ($oldversion < 2026122301) {
        // Questions in plain language were cached with the names they contained.
        $DB->delete_records('local_aibridge_cache', ['purpose' => 'nl_query']);
        cache_helper::purge_by_definition('local_aibridge', 'semantic');
        upgrade_plugin_savepoint(true, 2026122301, 'local', 'aibridge');
    }

    if ($oldversion < 2026122601) {
        // Answers were used again for other questions about the same page, and unusable answers were kept.
        $DB->delete_records('local_aibridge_cache');
        cache_helper::purge_by_definition('local_aibridge', 'semantic');
        upgrade_plugin_savepoint(true, 2026122601, 'local', 'aibridge');
    }

    return true;
}
