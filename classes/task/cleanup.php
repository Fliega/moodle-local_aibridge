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
 * Applies the retention periods: delivered outbox rows, cubes, cache, finished jobs, audit rows, archives.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup extends \core\task\scheduled_task {
    /**
     * Name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskcleanup', 'local_aibridge');
    }

    /**
     * Runs.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $now = time();
        $counts = [];
        $outbox = $now - max(1, config::int('outboxretentiondays')) * DAYSECS;
        $counts['outbox'] = $DB->count_records_select('local_aibridge_outbox', "status = 'sent' AND timesent < ?", [$outbox]);
        $DB->delete_records_select('local_aibridge_outbox', "status = 'sent' AND timesent < ?", [$outbox]);

        $metrics = $now - max(30, config::int('metricsretentiondays')) * DAYSECS;
        $counts['metrics'] = $DB->count_records_select('local_aibridge_metrics', 'hourstart < ?', [$metrics]);
        $DB->delete_records_select('local_aibridge_metrics', 'hourstart < ?', [$metrics]);

        $counts['cache'] = \local_aibridge\cache\semantic_cache::purge(max(1, config::int('cacheretentiondays')));

        $jobs = $now - 7 * DAYSECS;
        $counts['jobs'] = $DB->count_records_select(
            'local_aibridge_jobs',
            "status IN ('done', 'failed') AND timemodified < ?",
            [$jobs]
        );
        $DB->delete_records_select('local_aibridge_jobs', "status IN ('done', 'failed') AND timemodified < ?", [$jobs]);
        // Jobs stuck in "running" after a crashed worker are marked failed after an hour.
        $DB->execute(
            "UPDATE {local_aibridge_jobs} SET status = 'failed', error = ? WHERE status = 'running' AND timemodified < ?",
            [get_string('errorinterrupted', 'local_aibridge'), $now - HOURSECS]
        );

        $alerts = $now - 180 * DAYSECS;
        $counts['alerts'] = $DB->count_records_select('local_aibridge_alerts', 'timemodified < ?', [$alerts]);
        $DB->delete_records_select('local_aibridge_alerts', 'timemodified < ?', [$alerts]);

        $audit = config::int('auditretentiondays');
        $counts['audit'] = 0;
        if ($audit > 0) {
            $counts['audit'] = $DB->count_records_select('local_aibridge_audit', 'timecreated < ?', [$now - $audit * DAYSECS]);
            $DB->delete_records_select('local_aibridge_audit', 'timecreated < ?', [$now - $audit * DAYSECS]);
        }
        $counts['archives'] = \local_aibridge\lakehouse\logstore_compactor::expire(config::int('archiveretentiondays'));

        $summary = [];
        foreach ($counts as $what => $count) {
            $summary[] = "{$what} {$count}";
        }
        mtrace('local_aibridge: removed ' . implode(', ', $summary));
    }
}
