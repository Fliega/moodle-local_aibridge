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
 * AI disclosure log: every model call, without prompts or answers.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$page = optional_param('page', 0, PARAM_INT);
$perpage = 50;
$url = new moodle_url('/local/aibridge/audit.php');
admin_externalpage_setup('local_aibridge_audit', '', null, $url);
require_capability('local/aibridge:configure', context_system::instance());

$total = $DB->count_records('local_aibridge_audit');
$rows = $DB->get_records('local_aibridge_audit', null, 'id DESC', '*', $page * $perpage, $perpage);
$summary = $DB->get_records_sql("SELECT purpose, COUNT(1) AS calls, SUM(cached) AS cached, AVG(latencyms) AS latency,
                                        AVG(editratio) AS editratio, SUM(redactions) AS redactions
                                   FROM {local_aibridge_audit}
                                  WHERE timecreated > ?
                               GROUP BY purpose ORDER BY purpose", [time() - 30 * DAYSECS]);

$userids = array_filter(array_unique(array_map(static fn($r) => (int)$r->userid, $rows)));
$users = $userids ? $DB->get_records_list('user', 'id', $userids) : [];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_aibridge/audit_log', [
    'summary' => array_values(array_map(static fn($s) => ['purpose' => $s->purpose, 'calls' => (int)$s->calls,
        'cached' => (int)$s->cached, 'latency' => format_float((float)$s->latency / 1000, 1),
        'editratio' => $s->editratio === null ? '–' : round((float)$s->editratio * 100) . ' %',
        'redactions' => (int)$s->redactions], $summary)),
    'rows' => array_values(array_map(static fn($r) => [
        'time' => userdate((int)$r->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
        'user' => isset($users[$r->userid]) ? fullname($users[$r->userid]) : get_string('automatic', 'local_aibridge'),
        'purpose' => $r->purpose, 'mode' => $r->mode, 'provider' => $r->provider, 'model' => $r->model,
        'status' => $r->status, 'cached' => (bool)$r->cached, 'redactions' => (int)$r->redactions,
        'latency' => format_float((int)$r->latencyms / 1000, 2),
        'editratio' => $r->editratio === null ? '' : round((float)$r->editratio * 100) . ' %',
        'context' => ($ctx = context::instance_by_id((int)$r->contextid, IGNORE_MISSING))
            ? $ctx->get_context_name(false, true, false) : '',
    ], $rows)),
]);
echo $OUTPUT->paging_bar($total, $page, $perpage, $url);
echo $OUTPUT->footer();
