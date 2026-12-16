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
 * Maps an outbox row to an IMS Caliper 1.2 event.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class caliper_mapper {

    /** @var string Caliper 1.2 JSON-LD context. */
    public const CONTEXT = 'http://purl.imsglobal.org/ctx/caliper/v1p2';

    /**
     * The event.
     *
     * @param \stdClass $row Outbox row.
     * @return array
     */
    public static function map(\stdClass $row): array {
        global $CFG;
        $payload = json_decode((string)$row->payload, true) ?: [];
        $verb = verbs::of((string)$row->eventname, (string)$row->crud);
        $event = [
            '@context' => self::CONTEXT,
            'id' => 'urn:uuid:' . xapi_mapper::uuid((string)$row->id . ':' . (string)$row->eventname . ':' . pseudonym::site()),
            'type' => $verb['caliper_type'],
            'actor' => ['id' => $CFG->wwwroot . '/caliper/person/' . (pseudonym::of((int)$row->userid) ?: 'system'),
                'type' => (int)$row->userid ? 'Person' : 'SoftwareApplication'],
            'action' => $verb['caliper_action'],
            'object' => ['id' => verbs::object_iri($row), 'type' => (int)$row->cmid ? 'DigitalResource' : 'CourseOffering'],
            'eventTime' => gmdate('Y-m-d\TH:i:s.000\Z', (int)$row->timecreated),
            'edApp' => ['id' => $CFG->wwwroot, 'type' => 'SoftwareApplication'],
            'extensions' => ['eventname' => (string)$row->eventname],
        ];
        if ((int)$row->courseid > 1) {
            $event['group'] = ['id' => $CFG->wwwroot . '/course/view.php?id=' . (int)$row->courseid, 'type' => 'CourseOffering'];
        }
        $score = verbs::score($payload);
        if ($score !== null && $verb['caliper_type'] === 'GradeEvent') {
            $event['generated'] = ['id' => $event['id'] . '/score', 'type' => 'Score', 'scoreGiven' => round($score, 4),
                'maxScore' => 1.0];
        }
        return $event;
    }
}
