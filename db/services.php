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
 * Web services of local_aibridge. AJAX only, with a normal login session.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_aibridge_generate_content' => [
        'classname' => \local_aibridge\external\generate_content::class,
        'description' => 'Queues an AI draft: Moodle XML quiz, GIFT, rubric or distractor repair.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aibridge:generatecontent',
    ],
    'local_aibridge_get_job' => [
        'classname' => \local_aibridge\external\get_job::class,
        'description' => 'Returns the state and result of a background AI job.',
        'type' => 'read',
        'ajax' => true,
    ],
    'local_aibridge_query_analytics' => [
        'classname' => \local_aibridge\external\query_analytics::class,
        'description' => 'Returns data for a CoursePulse dashboard widget.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/aibridge:viewcoursedashboard',
    ],
    'local_aibridge_nl_query' => [
        'classname' => \local_aibridge\external\nl_query::class,
        'description' => 'Turns a question into a validated read-only analytics query and runs it.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aibridge:useai, local/aibridge:viewcoursedashboard, local/aibridge:viewinstitutionaldata',
    ],
    'local_aibridge_draft_nudge' => [
        'classname' => \local_aibridge\external\draft_nudge::class,
        'description' => 'Queues an AI draft of a check-in message for an engagement alert.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aibridge:sendnudges, local/aibridge:useai',
    ],
    'local_aibridge_send_nudge' => [
        'classname' => \local_aibridge\external\send_nudge::class,
        'description' => 'Sends the reviewed check-in message of an engagement alert, or dismisses it.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aibridge:sendnudges',
    ],
    'local_aibridge_replay_dlq' => [
        'classname' => \local_aibridge\external\replay_dlq::class,
        'description' => 'Moves dead-letter events back to the outbox.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aibridge:managedlq',
    ],
    'local_aibridge_ask_tutor' => [
        'classname' => \local_aibridge\external\ask_tutor::class,
        'description' => 'Answers a learner question about an activity in Socratic or hint mode.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aibridge:useai',
    ],
];
