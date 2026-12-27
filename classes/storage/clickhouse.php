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

namespace local_aibridge\storage;

use local_aibridge\client\http;
use local_aibridge\local\config;

/**
 * ClickHouse store over its HTTP interface. Needs no PHP extension.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class clickhouse implements driver {
    /** @var int Seconds per request. The time limit of the AI backend can be much higher and would hold cron. */
    private const TIMEOUT = 20;

    /**
     * Name.
     *
     * @return string
     */
    public function name(): string {
        return 'clickhouse';
    }

    /**
     * Needs a URL.
     *
     * @return array
     */
    public function available(): array {
        if (!preg_match('~^https?://~', config::str('clickhouseurl'))) {
            return ['ok' => false, 'message' => get_string('errornotconfigured', 'local_aibridge', 'clickhouseurl')];
        }
        return ['ok' => true, 'message' => ''];
    }

    /**
     * Database name, restricted to safe characters because it is part of SQL.
     *
     * @return string
     */
    private function db(): string {
        return preg_replace('/[^A-Za-z0-9_]/', '', config::str('clickhousedb')) ?: 'coursepulse';
    }

    /**
     * Runs a statement.
     *
     * @param string $sql
     * @param string|null $body Data after the statement, e.g. JSONEachRow lines.
     * @return string
     */
    private function query(string $sql, ?string $body = null): string {
        $state = $this->available();
        if (!$state['ok']) {
            throw new \moodle_exception('errorstorage', 'local_aibridge', '', $state['message']);
        }
        $url = rtrim(config::str('clickhouseurl'), '/') . '/?query=' . rawurlencode($sql);
        $headers = ['X-ClickHouse-User' => config::str('clickhouseuser'), 'X-ClickHouse-Key' => config::str('clickhousepassword'),
            'Content-Type' => 'text/plain'];
        $result = http::send('POST', $url, $headers, $body ?? '', self::TIMEOUT);
        if ($result['status'] >= 300) {
            throw new \moodle_exception('errorstorage', 'local_aibridge', '', 'ClickHouse HTTP ' . $result['status'] . ': ' .
                \core_text::substr(http::sanitise($result['body']), 0, 200));
        }
        return $result['body'];
    }

    /**
     * Creates the database and table.
     *
     * @return void
     */
    public function ensure_schema(): void {
        $db = $this->db();
        $this->query("CREATE DATABASE IF NOT EXISTS {$db}");
        $this->query("CREATE TABLE IF NOT EXISTS {$db}.events (time DateTime, eventid UInt64, site LowCardinality(String),
            actor String, verb LowCardinality(String), object String, courseid UInt64, statement String)
            ENGINE = ReplacingMergeTree ORDER BY (site, courseid, time, eventid) PARTITION BY toYYYYMM(time)");
    }

    /**
     * Inserts a batch as JSONEachRow.
     *
     * @param array $events
     * @return void
     */
    public function write(array $events): void {
        if (!$events) {
            return;
        }
        $site = \local_aibridge\local\pseudonym::site();
        $lines = '';
        foreach ($events as $e) {
            $lines .= json_encode(['time' => (int)$e['time'], 'eventid' => (int)$e['id'], 'site' => $site, 'actor' => $e['actor'],
                'verb' => $e['verb'], 'object' => $e['object'], 'courseid' => (int)$e['courseid'],
                'statement' => json_encode($e['statement'], JSON_UNESCAPED_SLASHES)], JSON_UNESCAPED_SLASHES) . "\n";
        }
        $this->query("INSERT INTO {$this->db()}.events FORMAT JSONEachRow", $lines);
    }

    /**
     * Deletes a person's events with a lightweight delete.
     *
     * @param string $pseudonym
     * @return int
     */
    public function erase(string $pseudonym): int {
        if (!preg_match('/^[0-9a-f]{32}$/', $pseudonym)) {
            return 0;
        }
        $this->query("ALTER TABLE {$this->db()}.events DELETE WHERE actor = '{$pseudonym}'");
        return -1;
    }
}
