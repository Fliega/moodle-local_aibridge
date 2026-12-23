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

use local_aibridge\local\config;

/**
 * TimescaleDB (PostgreSQL) store through PDO.
 *
 * Events go into a hypertable partitioned by time, so retention and range queries stay fast at hundreds of
 * millions of rows. Without the Timescale extension the table still works as a plain PostgreSQL table.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class timescaledb implements driver {
    /** @var \PDO|null Connection. */
    private ?\PDO $pdo = null;

    /**
     * Name.
     *
     * @return string
     */
    public function name(): string {
        return 'timescaledb';
    }

    /**
     * Needs pdo_pgsql and a DSN.
     *
     * @return array
     */
    public function available(): array {
        if (!extension_loaded('pdo_pgsql')) {
            return ['ok' => false, 'message' => get_string('errorextension', 'local_aibridge', 'pdo_pgsql')];
        }
        if (!str_starts_with(config::str('timescaledsn'), 'pgsql:')) {
            return ['ok' => false, 'message' => get_string('errornotconfigured', 'local_aibridge', 'timescaledsn')];
        }
        return ['ok' => true, 'message' => ''];
    }

    /**
     * Connection.
     *
     * @return \PDO
     */
    private function pdo(): \PDO {
        if (!$this->pdo) {
            $state = $this->available();
            if (!$state['ok']) {
                throw new \moodle_exception('errorstorage', 'local_aibridge', '', $state['message']);
            }
            try {
                $this->pdo = new \PDO(
                    config::str('timescaledsn'),
                    config::str('timescaleuser'),
                    config::str('timescalepassword'),
                    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 10]
                );
            } catch (\PDOException $e) {
                // The PDO message can contain the DSN; only the SQLSTATE goes out.
                throw new \moodle_exception('errorstorage', 'local_aibridge', '', 'connection failed (' . $e->getCode() . ')');
            }
        }
        return $this->pdo;
    }

    /**
     * Creates the hypertable.
     *
     * @return void
     */
    public function ensure_schema(): void {
        $pdo = $this->pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS coursepulse_events (
            time TIMESTAMPTZ NOT NULL, eventid BIGINT NOT NULL, site TEXT NOT NULL, actor TEXT NOT NULL,
            verb TEXT NOT NULL, object TEXT NOT NULL, courseid BIGINT NOT NULL, statement JSONB NOT NULL,
            PRIMARY KEY (site, eventid, time))');
        $pdo->exec('CREATE INDEX IF NOT EXISTS coursepulse_events_actor ON coursepulse_events (actor, time DESC)');
        try {
            $pdo->exec("SELECT create_hypertable('coursepulse_events', 'time', if_not_exists => TRUE)");
        } catch (\PDOException $e) {
            debugging('local_aibridge: TimescaleDB extension not available, using a plain table', DEBUG_DEVELOPER);
        }
    }

    /**
     * Inserts a batch; a replayed event is ignored thanks to the primary key.
     *
     * @param array $events
     * @return void
     */
    public function write(array $events): void {
        if (!$events) {
            return;
        }
        $pdo = $this->pdo();
        $site = \local_aibridge\local\pseudonym::site();
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO coursepulse_events (time, eventid, site, actor, verb, object, courseid, statement)
                VALUES (to_timestamp(?), ?, ?, ?, ?, ?, ?, ?::jsonb) ON CONFLICT DO NOTHING');
            foreach ($events as $e) {
                $stmt->execute([$e['time'], $e['id'], $site, $e['actor'], $e['verb'], $e['object'], $e['courseid'],
                    json_encode($e['statement'], JSON_UNESCAPED_SLASHES)]);
            }
            $pdo->commit();
        } catch (\PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new \moodle_exception('errorstorage', 'local_aibridge', '', 'insert failed (' . $ex->getCode() . ')');
        }
    }

    /**
     * Deletes a person's events.
     *
     * @param string $pseudonym
     * @return int
     */
    public function erase(string $pseudonym): int {
        $stmt = $this->pdo()->prepare('DELETE FROM coursepulse_events WHERE actor = ?');
        $stmt->execute([$pseudonym]);
        return $stmt->rowCount();
    }
}
