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
 * Adds the activity counts and engagement alerts of a course to its backup, when user data is included.
 *
 * The outbox is left out on purpose: it is a delivery queue, and a restored copy would send the same events twice.
 *
 * @package    local_aibridge
 * @category   backup
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_local_aibridge_plugin extends backup_local_plugin {
    /**
     * Defines the course level structure.
     *
     * @return backup_plugin_element
     */
    protected function define_course_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);
        if (!$this->get_setting_value('users')) {
            return $plugin;
        }

        $metrics = new backup_nested_element('aibridge_metrics');
        $metric = new backup_nested_element(
            'aibridge_metric',
            ['id'],
            ['userid', 'cmid', 'activitytype', 'hourstart', 'dayofweek', 'hourofday', 'events', 'writes']
        );
        $wrapper->add_child($metrics);
        $metrics->add_child($metric);
        $metric->set_source_table('local_aibridge_metrics', ['courseid' => backup::VAR_COURSEID], 'id ASC');
        $metric->annotate_ids('user', 'userid');

        $alerts = new backup_nested_element('aibridge_alerts');
        $alert = new backup_nested_element(
            'aibridge_alert',
            ['id'],
            ['userid', 'tier', 'zscore', 'baseline', 'recent', 'status', 'draft', 'senderid', 'timecreated', 'timemodified']
        );
        $wrapper->add_child($alerts);
        $alerts->add_child($alert);
        // A check-in message addresses the learner by name, so an anonymised backup goes without it.
        $draft = $this->get_setting_value('anonymize') ? 'NULL AS draft' : 'a.draft';
        $alert->set_source_sql(
            "SELECT a.id, a.userid, a.tier, a.zscore, a.baseline, a.recent, a.status, $draft, a.senderid,
                    a.timecreated, a.timemodified
               FROM {local_aibridge_alerts} a
              WHERE a.courseid = ?
           ORDER BY a.id ASC",
            [backup::VAR_COURSEID]
        );
        $alert->annotate_ids('user', 'userid');
        $alert->annotate_ids('user', 'senderid');

        return $plugin;
    }
}
