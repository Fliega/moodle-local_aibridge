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
 * Admin settings of local_aibridge, grouped in the order an admin sets the plugin up.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use local_aibridge\local\config;

$ADMIN->add('localplugins', new admin_category('local_aibridge', new lang_string('pluginname', 'local_aibridge')));

if ($hassiteconfig) {
    $c = 'local_aibridge';
    $d = config::DEFAULTS;
    $str = static fn(string $id) => new lang_string($id, $c);
    $help = static fn(string $id) => new lang_string($id . '_desc', $c);

    // Step 1: AI backend.
    $page = new admin_settingpage('local_aibridge_ai', new lang_string('settingsai', $c));
    if ($ADMIN->fulltree) {
        $page->add(new admin_setting_heading("$c/aiheading", '', $str('settingsai_intro')));
        $page->add(new admin_setting_configcheckbox("$c/aienabled", $str('aienabled'), $help('aienabled'), $d['aienabled']));
        $backends = ['mock' => $str('backend_mock'), 'openai' => $str('backend_openai'), 'core_ai' => $str('backend_core_ai')];
        $page->add(new admin_setting_configselect("$c/backend", $str('backend'), $help('backend'), $d['backend'], $backends));
        $page->add(new admin_setting_configselect(
            "$c/fallbackbackend",
            $str('fallbackbackend'),
            $help('fallbackbackend'),
            $d['fallbackbackend'],
            ['' => new lang_string('none')] + $backends
        ));
        $page->add(new admin_setting_configtext("$c/endpoint", $str('endpoint'), $help('endpoint'), $d['endpoint'], PARAM_URL));
        $page->add(new admin_setting_configpasswordunmask("$c/apikey", $str('apikey'), $help('apikey'), ''));
        $page->add(new admin_setting_configtext(
            "$c/fastmodel",
            $str('fastmodel'),
            $help('fastmodel'),
            $d['fastmodel'],
            PARAM_RAW_TRIMMED
        ));
        $page->add(new admin_setting_configtext(
            "$c/largemodel",
            $str('largemodel'),
            $help('largemodel'),
            $d['largemodel'],
            PARAM_RAW_TRIMMED
        ));
        $page->add(new admin_setting_configtext(
            "$c/embedmodel",
            $str('embedmodel'),
            $help('embedmodel'),
            $d['embedmodel'],
            PARAM_RAW_TRIMMED
        ));
        $page->add(new admin_setting_configtext("$c/timeout", $str('timeout'), $help('timeout'), $d['timeout'], PARAM_INT));
        $page->add(new admin_setting_configtextarea(
            "$c/allowedhosts",
            $str('allowedhosts'),
            $help('allowedhosts'),
            $d['allowedhosts'],
            PARAM_RAW_TRIMMED
        ));
        $page->add(new admin_setting_configtext(
            "$c/ratelimit",
            $str('ratelimit'),
            $help('ratelimit'),
            $d['ratelimit'],
            PARAM_INT
        ));
        $page->add(new admin_setting_configcheckbox(
            "$c/semanticcache",
            $str('semanticcache'),
            $help('semanticcache'),
            $d['semanticcache']
        ));
        $page->add(new admin_setting_configtext(
            "$c/similarity",
            $str('similarity'),
            $help('similarity'),
            $d['similarity'],
            PARAM_FLOAT
        ));
        $page->add(new admin_setting_configcheckbox(
            "$c/tutorenabled",
            $str('tutorenabled'),
            $help('tutorenabled'),
            $d['tutorenabled']
        ));
        $page->hide_if("$c/endpoint", "$c/backend", 'neq', 'openai');
        $page->hide_if("$c/apikey", "$c/backend", 'neq', 'openai');
        $page->hide_if("$c/similarity", "$c/semanticcache", 'notchecked');
    }
    $ADMIN->add('local_aibridge', $page);

    // Step 2: privacy.
    $page = new admin_settingpage('local_aibridge_privacy', new lang_string('settingsprivacy', $c));
    if ($ADMIN->fulltree) {
        $page->add(new admin_setting_heading("$c/privacyheading", '', $str('settingsprivacy_intro')));
        $page->add(new admin_setting_configcheckbox("$c/scrubber", $str('scrubber'), $help('scrubber'), $d['scrubber']));
        $page->add(new admin_setting_configtextarea(
            "$c/scrubpatterns",
            $str('scrubpatterns'),
            $help('scrubpatterns'),
            $d['scrubpatterns'],
            PARAM_RAW_TRIMMED
        ));
        $page->add(new admin_setting_configtext(
            "$c/scrubfields",
            $str('scrubfields'),
            $help('scrubfields'),
            $d['scrubfields'],
            PARAM_RAW_TRIMMED
        ));
        $page->add(new admin_setting_configtext("$c/mink", $str('mink'), $help('mink'), $d['mink'], PARAM_INT));
        $page->add(new admin_setting_configtext(
            "$c/laplaceepsilon",
            $str('laplaceepsilon'),
            $help('laplaceepsilon'),
            $d['laplaceepsilon'],
            PARAM_FLOAT
        ));
        foreach (['outboxretentiondays', 'cacheretentiondays', 'auditretentiondays'] as $name) {
            $page->add(new admin_setting_configtext("$c/$name", $str($name), $help($name), $d[$name], PARAM_INT));
        }
    }
    $ADMIN->add('local_aibridge', $page);

    // Step 3: CoursePulse capture and streaming.
    $page = new admin_settingpage('local_aibridge_pulse', new lang_string('settingspulse', $c));
    if ($ADMIN->fulltree) {
        $page->add(new admin_setting_heading("$c/pulseheading", '', $str('settingspulse_intro')));
        $page->add(new admin_setting_configcheckbox(
            "$c/pulseenabled",
            $str('pulseenabled'),
            $help('pulseenabled'),
            $d['pulseenabled']
        ));
        $page->add(new admin_setting_configtextarea(
            "$c/capturecomponents",
            $str('capturecomponents'),
            $help('capturecomponents'),
            $d['capturecomponents'],
            PARAM_RAW_TRIMMED
        ));
        $page->add(new admin_setting_configtext(
            "$c/outboxbatch",
            $str('outboxbatch'),
            $help('outboxbatch'),
            $d['outboxbatch'],
            PARAM_INT
        ));
        $page->add(new admin_setting_configtext(
            "$c/maxretries",
            $str('maxretries'),
            $help('maxretries'),
            $d['maxretries'],
            PARAM_INT
        ));
        $page->add(new admin_setting_configselect(
            "$c/telemetryformat",
            $str('telemetryformat'),
            $help('telemetryformat'),
            $d['telemetryformat'],
            ['xapi' => 'xAPI', 'caliper' => 'IMS Caliper 1.2']
        ));
        $page->add(new admin_setting_configcheckbox(
            "$c/kafkaenabled",
            $str('kafkaenabled'),
            $help('kafkaenabled'),
            $d['kafkaenabled']
        ));
        $page->add(new admin_setting_configtextarea(
            "$c/kafkabrokers",
            $str('kafkabrokers'),
            $help('kafkabrokers'),
            $d['kafkabrokers'],
            PARAM_RAW_TRIMMED
        ));
        $page->add(new \local_aibridge\admin\setting_topicprefix(
            "$c/topicprefix",
            $str('topicprefix'),
            $help('topicprefix'),
            $d['topicprefix']
        ));
        foreach (['highfreqpartitions', 'highfreqreplication', 'criticalpartitions', 'criticalreplication'] as $name) {
            $page->add(new admin_setting_configtext("$c/$name", $str($name), $help($name), $d[$name], PARAM_INT));
            $page->hide_if("$c/$name", "$c/kafkaenabled", 'notchecked');
        }
        $page->add(new admin_setting_configselect(
            "$c/kafka_security_protocol",
            $str('kafkasecurity'),
            $help('kafkasecurity'),
            '',
            ['' => 'PLAINTEXT', 'SSL' => 'SSL', 'SASL_SSL' => 'SASL_SSL', 'SASL_PLAINTEXT' => 'SASL_PLAINTEXT']
        ));
        $page->add(new admin_setting_configtext(
            "$c/kafka_sasl_mechanisms",
            $str('kafkasaslmechanism'),
            $help('kafkasaslmechanism'),
            '',
            PARAM_ALPHANUMEXT
        ));
        $page->add(new admin_setting_configtext("$c/kafka_sasl_username", $str('kafkasaslusername'), '', '', PARAM_RAW_TRIMMED));
        $page->add(new admin_setting_configpasswordunmask("$c/kafka_sasl_password", $str('kafkasaslpassword'), '', ''));
        foreach (
            ['kafkabrokers', 'topicprefix', 'kafka_security_protocol', 'kafka_sasl_mechanisms', 'kafka_sasl_username',
                'kafka_sasl_password'] as $name
        ) {
            $page->hide_if("$c/$name", "$c/kafkaenabled", 'notchecked');
        }
    }
    $ADMIN->add('local_aibridge', $page);

    // Step 4: storage.
    $page = new admin_settingpage('local_aibridge_storage', new lang_string('settingsstorage', $c));
    if ($ADMIN->fulltree) {
        $page->add(new admin_setting_heading("$c/storageheading", '', $str('settingsstorage_intro')));
        $page->add(new admin_setting_configselect(
            "$c/storagedriver",
            $str('storagedriver'),
            $help('storagedriver'),
            $d['storagedriver'],
            array_combine(
                \local_aibridge\storage\factory::DRIVERS,
                array_map(static fn($n) => new lang_string('driver_' . $n, $c), \local_aibridge\storage\factory::DRIVERS)
            )
        ));
        $page->add(new admin_setting_configtext(
            "$c/timescaledsn",
            $str('timescaledsn'),
            $help('timescaledsn'),
            '',
            PARAM_RAW_TRIMMED
        ));
        $page->add(new admin_setting_configtext("$c/timescaleuser", $str('dbuser'), '', '', PARAM_RAW_TRIMMED));
        $page->add(new admin_setting_configpasswordunmask("$c/timescalepassword", $str('dbpassword'), '', ''));
        $page->add(new admin_setting_configtext(
            "$c/clickhouseurl",
            $str('clickhouseurl'),
            $help('clickhouseurl'),
            '',
            PARAM_URL
        ));
        $page->add(new admin_setting_configtext("$c/clickhouseuser", $str('dbuser'), '', '', PARAM_RAW_TRIMMED));
        $page->add(new admin_setting_configpasswordunmask("$c/clickhousepassword", $str('dbpassword'), '', ''));
        $page->add(new admin_setting_configtext("$c/clickhousedb", $str('dbname'), '', $d['clickhousedb'], PARAM_ALPHANUMEXT));
        $page->add(new admin_setting_configpasswordunmask("$c/mongouri", $str('mongouri'), $help('mongouri'), ''));
        $page->add(new admin_setting_configtext("$c/mongodb", $str('dbname'), '', $d['mongodb'], PARAM_ALPHANUMEXT));
        $page->add(new admin_setting_configtext(
            "$c/metricsretentiondays",
            $str('metricsretentiondays'),
            $help('metricsretentiondays'),
            $d['metricsretentiondays'],
            PARAM_INT
        ));
        foreach (['timescaledsn', 'timescaleuser', 'timescalepassword'] as $name) {
            $page->hide_if("$c/$name", "$c/storagedriver", 'neq', 'timescaledb');
        }
        foreach (['clickhouseurl', 'clickhouseuser', 'clickhousepassword', 'clickhousedb'] as $name) {
            $page->hide_if("$c/$name", "$c/storagedriver", 'neq', 'clickhouse');
        }
        foreach (['mongouri', 'mongodb'] as $name) {
            $page->hide_if("$c/$name", "$c/storagedriver", 'neq', 'mongodb');
        }
    }
    $ADMIN->add('local_aibridge', $page);

    // Step 5: lakehouse.
    $page = new admin_settingpage('local_aibridge_lakehouse', new lang_string('settingslakehouse', $c));
    if ($ADMIN->fulltree) {
        $page->add(new admin_setting_heading("$c/lakeheading", '', $str('settingslakehouse_intro')));
        $page->add(new admin_setting_configcheckbox(
            "$c/exportenabled",
            $str('exportenabled'),
            $help('exportenabled'),
            $d['exportenabled']
        ));
        $page->add(new admin_setting_configtext("$c/colddays", $str('colddays'), $help('colddays'), $d['colddays'], PARAM_INT));
        $page->add(new admin_setting_configselect(
            "$c/archivetarget",
            $str('archivetarget'),
            $help('archivetarget'),
            $d['archivetarget'],
            ['local' => $str('archivetarget_local'), 's3' => $str('archivetarget_s3')]
        ));
        $page->add(new admin_setting_configtext("$c/s3endpoint", $str('s3endpoint'), $help('s3endpoint'), '', PARAM_URL));
        $page->add(new admin_setting_configtext("$c/s3region", $str('s3region'), '', $d['s3region'], PARAM_ALPHANUMEXT));
        $page->add(new admin_setting_configtext("$c/s3bucket", $str('s3bucket'), '', '', PARAM_RAW_TRIMMED));
        $page->add(new admin_setting_configtext("$c/s3key", $str('s3key'), '', '', PARAM_RAW_TRIMMED));
        $page->add(new admin_setting_configpasswordunmask("$c/s3secret", $str('s3secret'), '', ''));
        $page->add(new admin_setting_configcheckbox(
            "$c/purgelogstore",
            $str('purgelogstore'),
            $help('purgelogstore'),
            $d['purgelogstore']
        ));
        $page->add(new admin_setting_configtext(
            "$c/archiveretentiondays",
            $str('archiveretentiondays'),
            $help('archiveretentiondays'),
            $d['archiveretentiondays'],
            PARAM_INT
        ));
        foreach (['s3endpoint', 's3region', 's3bucket', 's3key', 's3secret'] as $name) {
            $page->hide_if("$c/$name", "$c/archivetarget", 'neq', 's3');
        }
        foreach (['colddays', 'archivetarget', 'purgelogstore', 'archiveretentiondays'] as $name) {
            $page->hide_if("$c/$name", "$c/exportenabled", 'notchecked');
        }
    }
    $ADMIN->add('local_aibridge', $page);

    // Step 6: analytics and browser AI.
    $page = new admin_settingpage('local_aibridge_analytics', new lang_string('settingsanalytics', $c));
    if ($ADMIN->fulltree) {
        $page->add(new admin_setting_configtext("$c/anomalyz", $str('anomalyz'), $help('anomalyz'), $d['anomalyz'], PARAM_FLOAT));
        $page->add(new admin_setting_configtext(
            "$c/anomalyalpha",
            $str('anomalyalpha'),
            $help('anomalyalpha'),
            $d['anomalyalpha'],
            PARAM_FLOAT
        ));
        $page->add(new admin_setting_configtext(
            "$c/funnelpassgrade",
            $str('funnelpassgrade'),
            $help('funnelpassgrade'),
            $d['funnelpassgrade'],
            PARAM_INT
        ));
        $page->add(new admin_setting_configtextarea("$c/funnels", $str('funnels'), $help('funnels'), '', PARAM_RAW_TRIMMED));
        $page->add(new admin_setting_configcheckbox(
            "$c/webgpuenabled",
            $str('webgpuenabled'),
            $help('webgpuenabled'),
            $d['webgpuenabled']
        ));
        $page->add(new admin_setting_configtext(
            "$c/webgpulibrary",
            $str('webgpulibrary'),
            $help('webgpulibrary'),
            '',
            PARAM_LOCALURL
        ));
        $page->add(new admin_setting_configtext(
            "$c/webgpumodel",
            $str('webgpumodel'),
            $help('webgpumodel'),
            $d['webgpumodel'],
            PARAM_RAW_TRIMMED
        ));
        $page->hide_if("$c/webgpulibrary", "$c/webgpuenabled", 'notchecked');
        $page->hide_if("$c/webgpumodel", "$c/webgpuenabled", 'notchecked');
    }
    $ADMIN->add('local_aibridge', $page);
}

// These pages check their own capability, so roles without site configuration can open them too.
$ADMIN->add('local_aibridge', new admin_externalpage(
    'local_aibridge_operations',
    new lang_string('operations', 'local_aibridge'),
    new moodle_url('/local/aibridge/lakehouse.php'),
    'local/aibridge:managedlq'
));
$ADMIN->add('local_aibridge', new admin_externalpage(
    'local_aibridge_audit',
    new lang_string('auditlog', 'local_aibridge'),
    new moodle_url('/local/aibridge/audit.php'),
    'local/aibridge:configure'
));
$ADMIN->add('local_aibridge', new admin_externalpage(
    'local_aibridge_institution',
    new lang_string('institution', 'local_aibridge'),
    new moodle_url('/local/aibridge/institution.php'),
    'local/aibridge:viewinstitutionaldata'
));
