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
 * MongoDB store through the mongodb extension (no Composer library needed).
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mongodb implements driver {
    /**
     * Name.
     *
     * @return string
     */
    public function name(): string {
        return 'mongodb';
    }

    /**
     * Needs ext-mongodb and a URI.
     *
     * @return array
     */
    public function available(): array {
        if (!extension_loaded('mongodb')) {
            return ['ok' => false, 'message' => get_string('errorextension', 'local_aibridge', 'mongodb')];
        }
        if (!preg_match('~^mongodb(\+srv)?://~', config::str('mongouri'))) {
            return ['ok' => false, 'message' => get_string('errornotconfigured', 'local_aibridge', 'mongouri')];
        }
        return ['ok' => true, 'message' => ''];
    }

    /**
     * Manager and namespace.
     *
     * @return array{0: object, 1: string}
     */
    private function connect(): array {
        $state = $this->available();
        if (!$state['ok']) {
            throw new \moodle_exception('errorstorage', 'local_aibridge', '', $state['message']);
        }
        $class = '\\MongoDB\\Driver\\Manager';
        $db = preg_replace('/[^A-Za-z0-9_]/', '', config::str('mongodb')) ?: 'coursepulse';
        return [new $class(config::str('mongouri'), ['connectTimeoutMS' => 10000]), $db . '.events'];
    }

    /**
     * Creates the indexes.
     *
     * @return void
     */
    public function ensure_schema(): void {
        [$manager, $ns] = $this->connect();
        [$db, $collection] = explode('.', $ns, 2);
        $command = '\\MongoDB\\Driver\\Command';
        $manager->executeCommand($db, new $command(['createIndexes' => $collection, 'indexes' => [
            ['key' => ['site' => 1, 'eventid' => 1], 'name' => 'site_eventid', 'unique' => true],
            ['key' => ['actor' => 1, 'time' => -1], 'name' => 'actor_time'],
            ['key' => ['courseid' => 1, 'time' => -1], 'name' => 'course_time'],
        ]]));
    }

    /**
     * Upserts a batch, so replays do not duplicate.
     *
     * @param array $events
     * @return void
     */
    public function write(array $events): void {
        if (!$events) {
            return;
        }
        [$manager, $ns] = $this->connect();
        $bulkclass = '\\MongoDB\\Driver\\BulkWrite';
        $dateclass = '\\MongoDB\\BSON\\UTCDateTime';
        $bulk = new $bulkclass(['ordered' => false]);
        $site = \local_aibridge\local\pseudonym::site();
        foreach ($events as $e) {
            $time = new $dateclass((int)$e['time'] * 1000);
            $bulk->update(['site' => $site, 'eventid' => (int)$e['id']], ['$set' => ['time' => $time,
                'actor' => $e['actor'], 'verb' => $e['verb'], 'object' => $e['object'], 'courseid' => (int)$e['courseid'],
                'statement' => $e['statement']]], ['upsert' => true]);
        }
        try {
            $manager->executeBulkWrite($ns, $bulk);
        } catch (\Exception $ex) {
            throw new \moodle_exception('errorstorage', 'local_aibridge', '', 'MongoDB write failed: ' . get_class($ex));
        }
    }

    /**
     * Deletes a person's events.
     *
     * @param string $pseudonym
     * @return int
     */
    public function erase(string $pseudonym): int {
        [$manager, $ns] = $this->connect();
        $bulkclass = '\\MongoDB\\Driver\\BulkWrite';
        $bulk = new $bulkclass();
        $bulk->delete(['actor' => $pseudonym], ['limit' => 0]);
        return (int)$manager->executeBulkWrite($ns, $bulk)->getDeletedCount();
    }
}
