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
 * CoursePulse operations: health check, dead-letter queue, archives and Kafka topics.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_aibridge\local\config;
use local_aibridge\streaming\kafka_producer;
use local_aibridge\streaming\topic_manager;

$view = optional_param('view', 'health', PARAM_ALPHA);
$views = ['health', 'dlq', 'archives', 'topics'];
$view = in_array($view, $views, true) ? $view : 'health';
$url = new moodle_url('/local/aibridge/lakehouse.php', ['view' => $view]);
admin_externalpage_setup('local_aibridge_operations', '', null, $url);
$context = context_system::instance();
require_capability('local/aibridge:managedlq', $context);

$tabs = array_map(static fn($v) => ['name' => get_string('ops_' . $v, 'local_aibridge'), 'active' => $v === $view,
    'url' => (new moodle_url('/local/aibridge/lakehouse.php', ['view' => $v]))->out(false)], $views);
$data = ['tabs' => $tabs, 'is' . $view => true];

if ($view === 'health') {
    $checks = [];
    // Managers may see this page without the right to change the settings.
    $canconfigure = has_capability('moodle/site:config', $context);
    $add = static function (string $key, string $state, string $detail, string $section = '') use (&$checks, $canconfigure) {
        $checks[] = ['label' => get_string('health_' . $key, 'local_aibridge'), 'detail' => $detail,
            'ok' => $state === 'ok', 'warn' => $state === 'warn', 'off' => $state === 'off',
            'statelabel' => get_string('state_' . $state, 'local_aibridge'),
            'fixurl' => $section && $canconfigure
                ? (new moodle_url('/admin/settings.php', ['section' => $section]))->out(false) : ''];
    };
    // AI backend.
    if (!config::bool('aienabled')) {
        $add('ai', 'off', get_string('aidisabled', 'local_aibridge'), 'local_aibridge_ai');
    } else {
        $health = \local_aibridge\client\router::client(config::str('backend'))->health();
        $add('ai', $health['ok'] ? 'ok' : 'warn', s($health['message'] ?? ''), 'local_aibridge_ai');
    }
    $add('scrubber', config::bool('scrubber') ? 'ok' : 'warn', config::bool('scrubber') ? ''
        : get_string('scrubberoff', 'local_aibridge'), 'local_aibridge_privacy');
    // Capture and delivery.
    // Erasure notices that wait for the stream to be switched on again are no backlog.
    $held = !config::bool('pulseenabled') || \local_aibridge\streaming\dispatcher::mode() === 'local'
        ? $DB->count_records('local_aibridge_outbox', ['priority' => 'tombstone', 'status' => 'retry']) : 0;
    $counts = $DB->get_records_sql_menu("SELECT status, COUNT(1) FROM {local_aibridge_outbox} GROUP BY status");
    $backlog = (int)($counts['pending'] ?? 0) + (int)($counts['retry'] ?? 0) - $held;
    $oldest = (int)$DB->get_field_select(
        'local_aibridge_outbox',
        'MIN(timecreated)',
        "status IN ('pending', 'retry')" . ($held ? " AND priority <> 'tombstone'" : '')
    );
    $lag = $oldest ? time() - $oldest : 0;
    $add(
        'outbox',
        !config::bool('pulseenabled') ? 'off' : ($lag > 900 ? 'warn' : 'ok'),
        get_string('outboxdetail', 'local_aibridge', ['backlog' => $backlog, 'lag' => format_time($lag),
        'dlq' => (int)($counts['dlq'] ?? 0)]) . ($held ? ' ' . get_string('outboxheld', 'local_aibridge', $held) : ''),
        'local_aibridge_pulse'
    );
    if (!config::bool('kafkaenabled')) {
        $add('kafka', 'off', get_string('kafkadirect', 'local_aibridge'), 'local_aibridge_pulse');
    } else if (!kafka_producer::extension_loaded()) {
        $add('kafka', 'warn', get_string('errorextension', 'local_aibridge', 'rdkafka'), 'local_aibridge_pulse');
    } else {
        $kh = (new kafka_producer())->health();
        $add(
            'kafka',
            $kh['ok'] ? 'ok' : 'warn',
            $kh['ok'] ? '' : get_string('kafkatopicsmissing', 'local_aibridge'),
            'local_aibridge_pulse'
        );
    }
    $driver = \local_aibridge\storage\factory::get();
    $state = $driver->available();
    $add('storage', $state['ok'] ? 'ok' : 'warn', get_string('driver_' . $driver->name(), 'local_aibridge') .
        ($state['ok'] ? '' : ': ' . $state['message']), 'local_aibridge_storage');
    $archives = $DB->get_record_sql('SELECT COUNT(1) AS files, SUM(rowcount) AS rowcount, MAX(partitionday) AS lastday
                                       FROM {local_aibridge_archives}');
    $add(
        'lakehouse',
        config::bool('exportenabled') ? 'ok' : 'off',
        get_string(
            'archivedetail',
            'local_aibridge',
            ['files' => (int)$archives->files, 'rows' => (int)$archives->rowcount, 'day' => $archives->lastday ?: '–']
        ),
        'local_aibridge_lakehouse'
    );
    $task = \core\task\manager::get_scheduled_task(\local_aibridge\task\dispatch_outbox::class);
    $last = $task ? (int)$task->get_last_run_time() : 0;
    $add('cron', $last && $last > time() - 600 ? 'ok' : 'warn', $last ? get_string(
        'lastrun',
        'local_aibridge',
        userdate($last)
    ) : get_string('neverrun', 'local_aibridge'));
    $data['checks'] = $checks;
}

if ($view === 'dlq') {
    $rows = $DB->get_records(
        'local_aibridge_outbox',
        ['status' => 'dlq'],
        'id DESC',
        'id, eventname, courseid, priority, retries, lasterror, timecreated',
        0,
        200
    );
    $data['dlq'] = array_values(array_map(static fn($r) => ['id' => (int)$r->id, 'eventname' => $r->eventname,
        'courseid' => (int)$r->courseid, 'priority' => $r->priority, 'retries' => (int)$r->retries,
        'error' => (string)$r->lasterror, 'time' => userdate((int)$r->timecreated, get_string(
            'strftimedatetimeshort',
            'langconfig'
        ))], $rows));
    $data['hasdlq'] = !empty($rows);
    $data['dlqtotal'] = $DB->count_records('local_aibridge_outbox', ['status' => 'dlq']);
    $PAGE->requires->js_call_amd('local_aibridge/dlq_manager', 'init');
}

if ($view === 'archives') {
    $rows = $DB->get_records('local_aibridge_archives', null, 'partitionday DESC', '*', 0, 200);
    $data['archives'] = array_values(array_map(static fn($r) => ['day' => $r->partitionday, 'location' => $r->location,
        'rows' => (int)$r->rowcount, 'size' => display_size((int)$r->bytes), 'sha' => substr($r->sha256, 0, 12),
        'purged' => (bool)$r->purged], $rows));
    $data['hasarchives'] = !empty($rows);
    $data['archiveroot'] = config::str('archivetarget') === 's3' ? 's3://' . config::str('s3bucket')
        : \local_aibridge\lakehouse\archive_store::local_root();
}

if ($view === 'topics') {
    try {
        $data['topics'] = array_map(static fn($t) => ['name' => $t['name'], 'partitions' => $t['partitions'],
            'replication' => $t['replication'], 'config' => implode(', ', array_map(
                static fn($k, $v) => "$k=$v",
                array_keys($t['config']),
                $t['config']
            ))], topic_manager::plan());
        $data['commands'] = implode("\n", topic_manager::create_commands());
        $data['groups'] = implode(', ', [topic_manager::consumer_group('lakehouse'), topic_manager::consumer_group('warehouse')]);
    } catch (moodle_exception $e) {
        $data['topicerror'] = $e->getMessage();
    }
    $data['rdkafka'] = kafka_producer::extension_loaded();
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_aibridge/operations', $data);
echo $OUTPUT->footer();
