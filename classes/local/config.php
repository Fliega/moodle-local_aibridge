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

namespace local_aibridge\local;

/**
 * Typed access to the plugin settings, with the defaults in one place.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class config {

    /** @var array Defaults of every setting. */
    public const DEFAULTS = [
        'aienabled' => 1,
        'pulseenabled' => 1,
        'backend' => 'mock',
        'fallbackbackend' => '',
        'endpoint' => 'http://127.0.0.1:11434',
        'apikey' => '',
        'fastmodel' => 'qwen2.5:3b',
        'largemodel' => 'llama3.1:8b',
        'embedmodel' => 'nomic-embed-text',
        'timeout' => 60,
        'allowedhosts' => '',
        'ratelimit' => 30,
        'semanticcache' => 1,
        'similarity' => 0.92,
        'scrubber' => 1,
        'scrubpatterns' => '',
        'scrubfields' => '',
        'mink' => 5,
        'laplaceepsilon' => 0,
        'capturecomponents' => '',
        'outboxbatch' => 500,
        'maxretries' => 6,
        'kafkaenabled' => 0,
        'kafkabrokers' => '',
        'topicprefix' => 'aibridge_cp_',
        'highfreqpartitions' => 6,
        'highfreqreplication' => 2,
        'criticalpartitions' => 3,
        'criticalreplication' => 3,
        'telemetryformat' => 'xapi',
        'storagedriver' => 'moodle_sql',
        'timescaledsn' => '',
        'timescaleuser' => '',
        'timescalepassword' => '',
        'clickhouseurl' => '',
        'clickhouseuser' => '',
        'clickhousepassword' => '',
        'clickhousedb' => 'coursepulse',
        'mongouri' => '',
        'mongodb' => 'coursepulse',
        'metricsretentiondays' => 400,
        'exportenabled' => 0,
        'colddays' => 90,
        'archivetarget' => 'local',
        's3endpoint' => '',
        's3region' => 'us-east-1',
        's3bucket' => '',
        's3key' => '',
        's3secret' => '',
        'purgelogstore' => 0,
        'archiveretentiondays' => 0,
        'outboxretentiondays' => 7,
        'cacheretentiondays' => 30,
        'auditretentiondays' => 730,
        'anomalyz' => 2.0,
        'anomalyalpha' => 0.3,
        'funnelpassgrade' => 50,
        'tutorenabled' => 0,
        'webgpuenabled' => 0,
        'webgpulibrary' => '',
        'webgpumodel' => 'Xenova/all-MiniLM-L6-v2',
    ];

    /**
     * A setting, or its default.
     *
     * @param string $name
     * @return mixed
     */
    public static function get(string $name) {
        $value = get_config('local_aibridge', $name);
        if ($value === false || $value === null || ($value === '' && (self::DEFAULTS[$name] ?? '') !== '')) {
            return self::DEFAULTS[$name] ?? null;
        }
        return $value;
    }

    /**
     * An integer setting.
     *
     * @param string $name
     * @return int
     */
    public static function int(string $name): int {
        return (int)self::get($name);
    }

    /**
     * A float setting.
     *
     * @param string $name
     * @return float
     */
    public static function float(string $name): float {
        return (float)self::get($name);
    }

    /**
     * A boolean setting.
     *
     * @param string $name
     * @return bool
     */
    public static function bool(string $name): bool {
        return (bool)self::get($name);
    }

    /**
     * A string setting.
     *
     * @param string $name
     * @return string
     */
    public static function str(string $name): string {
        return trim((string)self::get($name));
    }

    /**
     * Non-empty lines of a text setting.
     *
     * @param string $name
     * @return string[]
     */
    public static function lines(string $name): array {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', self::str($name)) ?: [])));
    }
}
