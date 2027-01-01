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

namespace local_aibridge\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Sends the reviewed check-in message of an alert, or dismisses the alert.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_nudge extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'alertid' => new external_value(PARAM_INT, 'Alert id'),
            'action' => new external_value(PARAM_ALPHA, 'send or dismiss'),
            'message' => new external_value(PARAM_RAW, 'Message text as reviewed by the teacher', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Sends or dismisses. Two teachers who act on an alert at the same moment send one message.
     *
     * @param int $alertid
     * @param string $action
     * @param string $message
     * @return array
     */
    public static function execute(int $alertid, string $action, string $message = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('alertid', 'action', 'message'));
        $lock = \core\lock\lock_config::get_lock_factory('local_aibridge')->get_lock('alert' . $params['alertid'], 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            return self::act($params);
        } finally {
            $lock->release();
        }
    }

    /**
     * Checks the access and the state of the alert, then sends or dismisses.
     *
     * @param array $params Validated parameters.
     * @return array
     */
    private static function act(array $params): array {
        global $DB, $USER;
        $alert = $DB->get_record('local_aibridge_alerts', ['id' => $params['alertid']], '*', MUST_EXIST);
        $context = \context_course::instance((int)$alert->courseid);
        self::validate_context($context);
        require_capability('local/aibridge:sendnudges', $context);
        \local_aibridge\analytics\group_access::require_learner((int)$alert->courseid, (int)$alert->userid);
        if (!in_array($alert->status, ['open', 'drafted'], true)) {
            throw new \moodle_exception('erroralertclosed', 'local_aibridge');
        }
        if ($params['action'] === 'dismiss') {
            $DB->update_record('local_aibridge_alerts', (object)['id' => $alert->id, 'status' => 'dismissed',
                'senderid' => $USER->id, 'timemodified' => time()]);
            \local_aibridge\event\alert_dismissed::fire($context->id, (int)$alert->id, [], (int)$alert->userid);
            \local_aibridge\analytics\dashboard::invalidate();
            return ['status' => 'dismissed'];
        }
        if ($params['action'] !== 'send') {
            throw new \invalid_parameter_exception('action');
        }
        $text = trim($params['message']);
        if ($text === '') {
            throw new \invalid_parameter_exception('message');
        }
        if (!is_enrolled($context, (int)$alert->userid, '', true)) {
            throw new \moodle_exception('errornotenrolled', 'local_aibridge');
        }
        $course = get_course((int)$alert->courseid);
        $url = new \moodle_url('/course/view.php', ['id' => $course->id]);
        $msg = new \core\message\message();
        $msg->component = 'local_aibridge';
        $msg->name = 'nudge';
        $msg->userfrom = $USER;
        $msg->userto = \core_user::get_user((int)$alert->userid, '*', MUST_EXIST);
        $name = format_string($course->fullname, true, ['context' => $context, 'escape' => false]);
        $msg->subject = get_string('nudgesubject', 'local_aibridge', $name);
        $msg->fullmessage = $text;
        $msg->fullmessageformat = FORMAT_PLAIN;
        $msg->fullmessagehtml = text_to_html(s($text), false, false, true);
        $msg->smallmessage = \core_text::substr($text, 0, 200);
        // Only the core messenger may send chat messages, plugins send notifications.
        $msg->notification = 1;
        $msg->courseid = $course->id;
        $msg->contexturl = $url->out(false);
        $msg->contexturlname = $name;
        if (!message_send($msg)) {
            throw new \moodle_exception('errornudgenotsent', 'local_aibridge');
        }
        $DB->update_record('local_aibridge_alerts', (object)['id' => $alert->id, 'status' => 'sent', 'draft' => $text,
            'senderid' => $USER->id, 'timemodified' => time()]);
        if ((int)$alert->auditid) {
            $ratio = \local_aibridge\local\audit::saved((int)$alert->auditid, (string)$alert->draft, $text);
            \local_aibridge\event\ai_draft_saved::fire(
                $context->id,
                (int)$alert->auditid,
                ['purpose' => 'nudge', 'items' => 1, 'editratio' => $ratio]
            );
        }
        \local_aibridge\event\nudge_sent::fire($context->id, (int)$alert->id, [], (int)$alert->userid);
        \local_aibridge\analytics\dashboard::invalidate();
        return ['status' => 'sent'];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['status' => new external_value(PARAM_ALPHA, 'sent or dismissed')]);
    }
}
