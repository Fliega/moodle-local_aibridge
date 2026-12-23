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

namespace local_aibridge\telemetry;

use local_aibridge\local\pseudonym;

/**
 * Maps an outbox row to an xAPI statement (1.0.3, accepted by 2.0 LRSs).
 *
 * The actor is an account with the site pseudonym, never a name or e-mail address.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class xapi_mapper {
    /**
     * The statement.
     *
     * @param \stdClass $row Outbox row.
     * @return array
     */
    public static function map(\stdClass $row): array {
        global $CFG;
        $payload = json_decode((string)$row->payload, true) ?: [];
        $verb = verbs::of((string)$row->eventname, (string)$row->crud);
        $statement = [
            'id' => self::uuid((string)$row->id . ':' . (string)$row->eventname . ':' . pseudonym::site()),
            'actor' => ['objectType' => 'Agent', 'account' => ['homePage' => $CFG->wwwroot,
                'name' => pseudonym::of((int)$row->userid) ?: 'system']],
            'verb' => ['id' => $verb['xapi'], 'display' => ['en-US' => verbs::display($verb['xapi'])]],
            'object' => ['objectType' => 'Activity', 'id' => verbs::object_iri($row),
                'definition' => ['type' => (int)$row->cmid ? 'http://adlnet.gov/expapi/activities/module'
                    : 'http://adlnet.gov/expapi/activities/course']],
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z', (int)$row->timecreated),
            'context' => [
                'platform' => 'Moodle',
                'extensions' => [
                    $CFG->wwwroot . '/xapi/eventname' => (string)$row->eventname,
                    $CFG->wwwroot . '/xapi/courseid' => (int)$row->courseid,
                ],
            ],
        ];
        if ((int)$row->courseid > 1) {
            $statement['context']['contextActivities']['parent'] = [['objectType' => 'Activity',
                'id' => $CFG->wwwroot . '/course/view.php?id=' . (int)$row->courseid]];
        }
        $score = verbs::score($payload);
        if ($score !== null) {
            $statement['result'] = ['score' => ['scaled' => round($score, 4)]];
        }
        return $statement;
    }

    /**
     * Name-based UUID (version 5 layout), so a replayed event gets the same statement id and LRSs deduplicate.
     *
     * @param string $name
     * @return string
     */
    public static function uuid(string $name): string {
        $hash = sha1('local_aibridge:' . $name);
        return sprintf(
            '%s-%s-5%s-%x%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            (hexdec($hash[16]) & 0x3) | 0x8,
            substr($hash, 17, 3),
            substr($hash, 20, 12)
        );
    }
}
