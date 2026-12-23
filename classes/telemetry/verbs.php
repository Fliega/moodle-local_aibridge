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

/**
 * Which learning verb a Moodle event stands for.
 *
 * Shared by the xAPI and Caliper mappers so both formats describe an event the same way.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class verbs {
    /** @var array Event name to [xAPI verb, Caliper event type, Caliper action]. */
    private const MAP = [
        '\\core\\event\\user_loggedin' => ['http://adlnet.gov/expapi/verbs/logged-in', 'SessionEvent', 'LoggedIn'],
        '\\core\\event\\user_loggedout' => ['https://w3id.org/xapi/adl/verbs/logged-out', 'SessionEvent', 'LoggedOut'],
        '\\core\\event\\course_viewed' => ['http://id.tincanapi.com/verb/viewed', 'NavigationEvent', 'NavigatedTo'],
        '\\mod_quiz\\event\\attempt_started' => ['http://adlnet.gov/expapi/verbs/attempted', 'AssessmentEvent', 'Started'],
        '\\mod_quiz\\event\\attempt_submitted' => ['http://adlnet.gov/expapi/verbs/completed', 'AssessmentEvent', 'Submitted'],
        '\\mod_quiz\\event\\attempt_becameoverdue' => ['http://adlnet.gov/expapi/verbs/suspended', 'AssessmentEvent', 'Paused'],
        '\\mod_assign\\event\\assessable_submitted' => [
            'http://activitystrea.ms/schema/1.0/submit',
            'AssignableEvent',
            'Submitted',
        ],
        '\\mod_assign\\event\\submission_graded' => ['http://adlnet.gov/expapi/verbs/scored', 'GradeEvent', 'Graded'],
        '\\core\\event\\user_graded' => ['http://adlnet.gov/expapi/verbs/scored', 'GradeEvent', 'Graded'],
        '\\mod_forum\\event\\post_created' => ['http://adlnet.gov/expapi/verbs/commented', 'MessageEvent', 'Posted'],
        '\\mod_forum\\event\\discussion_created' => ['http://adlnet.gov/expapi/verbs/shared', 'MessageEvent', 'Posted'],
        '\\core\\event\\course_module_completion_updated' => ['http://adlnet.gov/expapi/verbs/completed', 'Event', 'Completed'],
        '\\core\\event\\course_completed' => ['http://adlnet.gov/expapi/verbs/completed', 'Event', 'Completed'],
        '\\core\\event\\user_enrolment_created' => ['http://adlnet.gov/expapi/verbs/registered', 'Event', 'Activated'],
        '\\core\\event\\user_enrolment_deleted' => ['https://w3id.org/xapi/adl/verbs/unregistered', 'Event', 'Deactivated'],
        '\\mod_h5pactivity\\event\\statement_received' => ['http://adlnet.gov/expapi/verbs/interacted', 'Event', 'Used'],
    ];

    /**
     * Verbs of an event.
     *
     * @param string $eventname
     * @param string $crud
     * @return array{xapi: string, caliper_type: string, caliper_action: string}
     */
    public static function of(string $eventname, string $crud): array {
        if (isset(self::MAP[$eventname])) {
            [$x, $t, $a] = self::MAP[$eventname];
        } else if (str_ends_with($eventname, '_viewed') || $crud === 'r') {
            [$x, $t, $a] = ['http://id.tincanapi.com/verb/viewed', 'ViewEvent', 'Viewed'];
        } else if ($crud === 'c') {
            [$x, $t, $a] = ['http://activitystrea.ms/schema/1.0/create', 'Event', 'Created'];
        } else if ($crud === 'u') {
            [$x, $t, $a] = ['http://activitystrea.ms/schema/1.0/update', 'Event', 'Modified'];
        } else {
            [$x, $t, $a] = ['http://activitystrea.ms/schema/1.0/delete', 'Event', 'Deleted'];
        }
        return ['xapi' => $x, 'caliper_type' => $t, 'caliper_action' => $a];
    }

    /**
     * Short display name of an xAPI verb IRI.
     *
     * @param string $iri
     * @return string
     */
    public static function display(string $iri): string {
        return str_replace('-', ' ', basename($iri));
    }

    /**
     * IRI of the object of an event.
     *
     * @param \stdClass $row Outbox row.
     * @return string
     */
    public static function object_iri(\stdClass $row): string {
        global $CFG;
        if ((int)$row->cmid > 0 && str_starts_with((string)$row->component, 'mod_')) {
            return $CFG->wwwroot . '/mod/' . substr((string)$row->component, 4) . '/view.php?id=' . (int)$row->cmid;
        }
        if ((int)$row->courseid > 1) {
            return $CFG->wwwroot . '/course/view.php?id=' . (int)$row->courseid;
        }
        return $CFG->wwwroot . '/';
    }

    /**
     * Normalised score from the payload, when the event carries one.
     *
     * @param array $payload
     * @return float|null 0 to 1.
     */
    public static function score(array $payload): ?float {
        $other = $payload['other'] ?? [];
        $grade = $other['finalgrade'] ?? $other['grade'] ?? $other['sumgrades'] ?? null;
        $max = $other['grademax'] ?? $other['maxgrade'] ?? $other['sumgradesmax'] ?? null;
        if (!is_numeric($grade) || !is_numeric($max) || (float)$max <= 0) {
            return null;
        }
        return max(0.0, min(1.0, (float)$grade / (float)$max));
    }
}
