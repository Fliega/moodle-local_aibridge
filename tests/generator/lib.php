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
 * Data generator of local_aibridge.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_aibridge_generator extends component_generator_base {

    /**
     * Adds hourly activity for a learner.
     *
     * @param array $record courseid, userid, and optionally cmid, activitytype, hourstart, events, writes.
     * @return stdClass
     */
    public function create_metric(array $record): stdClass {
        global $DB;
        $hourstart = intdiv((int)($record['hourstart'] ?? time()), HOURSECS) * HOURSECS;
        $row = (object)[
            'courseid' => (int)$record['courseid'], 'userid' => (int)$record['userid'], 'cmid' => (int)($record['cmid'] ?? 0),
            'activitytype' => $record['activitytype'] ?? 'resource', 'hourstart' => $hourstart,
            'dayofweek' => (int)gmdate('N', $hourstart) - 1, 'hourofday' => (int)gmdate('G', $hourstart),
            'events' => (int)($record['events'] ?? 1), 'writes' => (int)($record['writes'] ?? 0),
        ];
        $row->id = $DB->insert_record('local_aibridge_metrics', $row);
        return $row;
    }

    /**
     * Creates an open engagement alert.
     *
     * @param array $record courseid, userid, and optionally tier, zscore, status, draft.
     * @return stdClass
     */
    public function create_alert(array $record): stdClass {
        global $DB;
        $row = (object)[
            'courseid' => (int)$record['courseid'], 'userid' => (int)$record['userid'], 'tier' => $record['tier'] ?? 'watchlist',
            'zscore' => (float)($record['zscore'] ?? -2.5), 'baseline' => 12.0, 'recent' => 2.0,
            'status' => $record['status'] ?? 'open', 'draft' => $record['draft'] ?? null, 'auditid' => 0, 'senderid' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ];
        $row->id = $DB->insert_record('local_aibridge_alerts', $row);
        return $row;
    }

    /**
     * Behat step support: creates alerts from a table.
     *
     * @param array $data
     * @return void
     */
    public function create_alerts_for_behat(array $data): void {
        $this->create_alert($data);
    }
}
