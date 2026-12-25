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
 * Restores the activity counts and engagement alerts written by backup_local_aibridge_plugin.
 *
 * Rows that already exist in the target course are kept and not added a second time. Times stay as they were, because
 * they describe what learners did, not what is planned.
 *
 * @package    local_aibridge
 * @category   backup
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_aibridge_plugin extends restore_local_plugin {
    /**
     * Defines the course level paths.
     *
     * @return restore_path_element[]
     */
    protected function define_course_plugin_structure() {
        if (!$this->get_setting_value('users')) {
            return [];
        }
        return [
            new restore_path_element($this->get_namefor('metric'), $this->get_pathfor('/aibridge_metrics/aibridge_metric')),
            new restore_path_element($this->get_namefor('alert'), $this->get_pathfor('/aibridge_alerts/aibridge_alert')),
        ];
    }

    /**
     * Restores the count of one learner, activity and hour.
     *
     * Activities are restored after the course, so the old id is stored as a negative number until
     * {@see self::after_restore_course()} replaces it.
     *
     * @param array|stdClass $data Backup data.
     */
    public function process_local_aibridge_metric($data) {
        global $DB;
        $data = (object)$data;
        $userid = (int)$this->get_mappingid('user', $data->userid);
        if (!$userid) {
            return;
        }
        $known = in_array($data->activitytype, \local_aibridge\analytics\engagement::TYPES, true);
        $key = [
            'courseid' => (int)$this->task->get_courseid(),
            'userid' => $userid,
            'cmid' => -abs((int)$data->cmid),
            'activitytype' => $known ? $data->activitytype : 'other',
            'hourstart' => max(0, (int)$data->hourstart),
        ];
        if ($DB->record_exists('local_aibridge_metrics', $key)) {
            return;
        }
        $DB->insert_record('local_aibridge_metrics', (object)($key + [
            'dayofweek' => max(0, min(6, (int)$data->dayofweek)),
            'hourofday' => max(0, min(23, (int)$data->hourofday)),
            'events' => max(0, (int)$data->events),
            'writes' => max(0, (int)$data->writes),
        ]));
    }

    /**
     * Restores one engagement alert.
     *
     * @param array|stdClass $data Backup data.
     */
    public function process_local_aibridge_alert($data) {
        global $DB;
        $data = (object)$data;
        $userid = (int)$this->get_mappingid('user', $data->userid);
        $status = (string)$data->status;
        if (!$userid || !in_array($status, ['open', 'drafted', 'sent', 'dismissed'], true)) {
            return;
        }
        $key = [
            'courseid' => (int)$this->task->get_courseid(),
            'userid' => $userid,
            'timecreated' => (int)$data->timecreated,
        ];
        if ($DB->record_exists('local_aibridge_alerts', $key)) {
            return;
        }
        $draft = (string)($data->draft ?? '');
        $DB->insert_record('local_aibridge_alerts', (object)($key + [
            'tier' => $data->tier === 'atrisk' ? 'atrisk' : 'watchlist',
            'zscore' => (float)$data->zscore,
            'baseline' => (float)$data->baseline,
            'recent' => (float)$data->recent,
            'status' => $status === 'drafted' && $draft === '' ? 'open' : $status,
            'draft' => $draft === '' ? null : $draft,
            // The log of AI calls belongs to the site and is not part of a backup.
            'auditid' => 0,
            'senderid' => (int)$this->get_mappingid('user', $data->senderid, 0),
            'timemodified' => (int)$data->timemodified,
        ]));
    }

    /**
     * Links the restored counts to the restored activities. Counts of activities that were not restored are removed.
     */
    protected function after_restore_course() {
        global $DB;
        $courseid = (int)$this->task->get_courseid();
        $placeholders = $DB->get_fieldset_sql(
            'SELECT DISTINCT cmid FROM {local_aibridge_metrics} WHERE courseid = ? AND cmid < 0',
            [$courseid]
        );
        foreach ($placeholders as $placeholder) {
            $where = ['courseid' => $courseid, 'cmid' => $placeholder];
            $cmid = (int)$this->get_mappingid('course_module', abs((int)$placeholder));
            if ($cmid) {
                $DB->set_field('local_aibridge_metrics', 'cmid', $cmid, $where);
            } else {
                $DB->delete_records('local_aibridge_metrics', $where);
            }
        }
        \local_aibridge\analytics\dashboard::invalidate();
    }
}
