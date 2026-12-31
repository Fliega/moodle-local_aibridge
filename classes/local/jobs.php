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

use local_aibridge\client\router;
use local_aibridge\parser\distractor_parser;
use local_aibridge\parser\gift_parser;
use local_aibridge\parser\moodle_xml_parser;
use local_aibridge\parser\rubric_parser;

/**
 * Background AI jobs.
 *
 * A model call can take a minute on a small CPU server, far longer than a web request should wait. Requests
 * are stored as jobs and run by an ad hoc task; the page polls {@see \local_aibridge\external\get_job}.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jobs {
    /** @var string[] Purposes a job can have. */
    public const PURPOSES = ['quiz_xml', 'gift', 'rubric', 'distractors', 'nudge', 'summary'];

    /** @var string[] Capabilities a check-in draft needs. Every other purpose needs generatecontent. */
    private const NUDGE_CAPABILITIES = ['local/aibridge:sendnudges', 'local/aibridge:useai'];

    /** @var int Jobs a user may have waiting at once. */
    public const MAX_QUEUED = 5;

    /**
     * Queues a job.
     *
     * @param string $purpose
     * @param array $params Validated parameters of the purpose.
     * @param int $contextid
     * @return int Job id.
     * @throws \moodle_exception
     */
    public static function queue(string $purpose, array $params, int $contextid): int {
        global $DB, $USER;
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new \invalid_parameter_exception('purpose');
        }
        // The router checks this again when the job runs. Here the person can still be asked.
        policy::require_accepted((int)$USER->id);
        $waiting = $DB->count_records_select(
            'local_aibridge_jobs',
            "userid = ? AND status IN ('queued', 'running')",
            [$USER->id]
        );
        if ($waiting >= self::MAX_QUEUED) {
            throw new \moodle_exception('errortoomanyjobs', 'local_aibridge', '', self::MAX_QUEUED);
        }
        $now = time();
        $id = (int)$DB->insert_record('local_aibridge_jobs', (object)[
            'userid' => $USER->id, 'contextid' => $contextid, 'purpose' => $purpose,
            'request' => json_encode($params, JSON_UNESCAPED_UNICODE), 'result' => null, 'status' => 'queued',
            'error' => null, 'auditid' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $task = new \local_aibridge\task\async_ai_job();
        $task->set_custom_data(['jobid' => $id]);
        // Run as the requesting user, so capability checks and the audit see the right person.
        $task->set_userid((int)$USER->id);
        \core\task\manager::queue_adhoc_task($task);
        return $id;
    }

    /**
     * Runs a job. Called by the ad hoc task, or directly in tests.
     *
     * @param int $jobid
     * @return void
     */
    public static function run(int $jobid): void {
        global $DB;
        $job = $DB->get_record('local_aibridge_jobs', ['id' => $jobid]);
        if ($job && $job->status === 'running') {
            // The task runs again after its process was ended in the middle. The draft would otherwise wait for hours.
            $DB->update_record('local_aibridge_jobs', (object)['id' => $job->id, 'status' => 'failed',
                'error' => get_string('errorinterrupted', 'local_aibridge'), 'timemodified' => time()]);
            return;
        }
        if (!$job || $job->status !== 'queued') {
            return;
        }
        $DB->update_record('local_aibridge_jobs', (object)['id' => $job->id, 'status' => 'running', 'timemodified' => time()]);
        try {
            $context = \context::instance_by_id((int)$job->contextid);
            $params = json_decode((string)$job->request, true) ?: [];
            // The person may have lost the role while the job was waiting.
            foreach ($job->purpose === 'nudge' ? self::NUDGE_CAPABILITIES : ['local/aibridge:generatecontent'] as $capability) {
                require_capability($capability, $context, (int)$job->userid);
            }
            [$result, $auditid] = actor::run_as(
                (int)$job->userid,
                fn() => self::execute((string)$job->purpose, $params, $context)
            );
            $DB->update_record('local_aibridge_jobs', (object)['id' => $job->id, 'status' => 'done', 'auditid' => $auditid,
                'result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'timemodified' => time()]);
        } catch (\Throwable $e) {
            $DB->update_record('local_aibridge_jobs', (object)['id' => $job->id, 'status' => 'failed',
                'error' => \core_text::substr(\local_aibridge\client\http::sanitise($e->getMessage()), 0, 255),
                'timemodified' => time()]);
            mtrace('local_aibridge job ' . $job->id . ' failed: ' . \local_aibridge\client\http::sanitise($e->getMessage()));
        }
    }

    /**
     * Builds the prompt, calls the model and parses the answer.
     *
     * @param string $purpose
     * @param array $params
     * @param \context $context
     * @return array{0: array, 1: int} Result and audit id.
     */
    private static function execute(string $purpose, array $params, \context $context): array {
        $source = self::source($params, $context);
        $topic = plain::strip((string)($params['topic'] ?? ''));
        $count = max(1, min(20, (int)($params['count'] ?? 5)));
        $course = $context->get_course_context(false);
        // Nobody waits in front of a page here, so a slow model gets more time than in the tutor.
        $options = ['scrubcontext' => $course ?: null, 'background' => true];
        switch ($purpose) {
            case 'quiz_xml':
            case 'gift':
                $request = $purpose === 'gift' ? prompts::gift($source, $count, $topic, $context->id)
                    : prompts::quiz_xml($source, $count, $topic, $context->id);
                $call = router::run($request, $options);
                $parsed = $purpose === 'gift' ? gift_parser::parse($call['text']) : moodle_xml_parser::parse($call['text']);
                $parsed['xml'] = moodle_xml_parser::write($parsed['questions'], $topic);
                $parsed['gift'] = gift_parser::write($parsed['questions']);
                break;
            case 'rubric':
                $call = router::run(prompts::rubric($source, $topic, $context->id), $options);
                $parsed = rubric_parser::parse($call['text']);
                $parsed['maxscore'] = rubric_parser::max_score($parsed['criteria']);
                break;
            case 'distractors':
                [$question, $correct, $weak, $keep] = self::question_options($params);
                $call = router::run(prompts::distractors($question, $correct, $weak, $context->id), $options);
                $parsed = distractor_parser::parse($call['text'], $correct, $keep);
                break;
            case 'nudge':
                $call = self::nudge($params, $context, $options);
                $parsed = ['message' => self::clean_message($call['text'])];
                break;
            default:
                $call = router::run(prompts::summary($source, $context->id), $options);
                $parsed = ['summary' => trim($call['text'])];
        }
        if (($parsed['questions'] ?? $parsed['criteria'] ?? $parsed['distractors'] ?? null) === []) {
            // Nothing usable in the answer: the next attempt gets a new one instead of the same from the cache.
            \local_aibridge\cache\semantic_cache::forget($call['hash']);
        }
        $parsed['provider'] = $call['provider'];
        $parsed['cached'] = $call['cached'];
        $parsed['redactions'] = $call['redactions'];
        $parsed['auditid'] = $call['auditid'];
        $parsed['draft'] = $call['text'];
        return [$parsed, (int)$call['auditid']];
    }

    /**
     * Source text: pasted text, or the content of an activity in the course.
     *
     * @param array $params
     * @param \context $context
     * @return string
     */
    private static function source(array $params, \context $context): string {
        $text = trim((string)($params['text'] ?? ''));
        if (!empty($params['cmid'])) {
            $course = $context->get_course_context();
            [, $cm] = get_course_and_cm_from_cmid((int)$params['cmid'], '', $course->instanceid);
            $text = trim(\local_aibridge\context\extractor::from_cm($cm) . "\n\n" . $text);
        }
        return clean_param($text, PARAM_RAW);
    }

    /**
     * A multiple-choice question the current user may edit in its own question bank.
     *
     * @param int $questionid
     * @return \stdClass id, questiontext and qtype.
     * @throws \moodle_exception
     */
    public static function require_question(int $questionid): \stdClass {
        global $CFG, $DB;
        require_once($CFG->libdir . '/questionlib.php');
        $question = $DB->get_record('question', ['id' => $questionid], 'id, questiontext, questiontextformat, qtype', MUST_EXIST);
        question_require_capability_on($questionid, 'edit');
        if ($question->qtype !== 'multichoice') {
            throw new \moodle_exception('errornotmultichoice', 'local_aibridge');
        }
        return $question;
    }

    /**
     * Question text, correct answer, weak options and the options that stay.
     *
     * @param array $params questionid, weak (answer ids).
     * @return array
     */
    private static function question_options(array $params): array {
        global $DB;
        $question = self::require_question((int)($params['questionid'] ?? 0));
        $answers = $DB->get_records('question_answers', ['question' => $question->id], 'id', 'id, answer, answerformat, fraction');
        $weakids = array_map('intval', (array)($params['weak'] ?? []));
        $correct = '';
        $weak = [];
        $keep = [];
        foreach ($answers as $answer) {
            $text = (int)$answer->answerformat === FORMAT_HTML
                ? \local_aibridge\context\extractor::html_to_text((string)$answer->answer) : plain::strip((string)$answer->answer);
            if ((float)$answer->fraction >= 1.0 || ($correct === '' && (float)$answer->fraction > 0)) {
                $correct = $text;
            } else if (in_array((int)$answer->id, $weakids, true)) {
                $weak[] = $text;
            } else {
                $keep[] = $text;
            }
        }
        if (!$weak) {
            throw new \moodle_exception('errornoweak', 'local_aibridge');
        }
        $text = (int)$question->questiontextformat === FORMAT_HTML
            ? \local_aibridge\context\extractor::html_to_text((string)$question->questiontext) : (string)$question->questiontext;
        return [$text, $correct, $weak, $keep];
    }

    /**
     * Drafts a check-in message for an alert.
     *
     * @param array $params alertid.
     * @param \context $context Course context.
     * @param array $options Router options.
     * @return array Router result.
     */
    private static function nudge(array $params, \context $context, array $options): array {
        global $DB;
        $alert = $DB->get_record('local_aibridge_alerts', ['id' => (int)($params['alertid'] ?? 0)], '*', MUST_EXIST);
        self::require_open((int)$alert->id);
        \local_aibridge\analytics\group_access::require_learner((int)$alert->courseid, (int)$alert->userid, actor::id());
        $course = get_course((int)$alert->courseid);
        $user = \core_user::get_user((int)$alert->userid, 'id, firstname, lastname, lastaccess', MUST_EXIST);
        $facts = [
            'Activity in the last 7 days is ' . round((float)$alert->recent, 1) . ' events per day, usually ' .
                round((float)$alert->baseline, 1) . '.',
        ];
        $deadlines = \local_aibridge\analytics\engagement::missed_deadlines((int)$course->id, (int)$user->id);
        if ($deadlines) {
            $facts[] = 'Missed deadlines: ' . implode(', ', $deadlines) . '.';
        }
        // The scrubber turns the first name into the learner token and back, so the model never sees it.
        $call = router::run(prompts::nudge(
            $user->firstname . ' ' . $user->lastname,
            format_string($course->fullname, true, ['escape' => false]),
            $facts,
            $context->id
        ), $options + ['nocache' => true]);
        // Somebody may have answered the alert while the model was writing.
        self::require_open((int)$alert->id);
        $DB->update_record('local_aibridge_alerts', (object)['id' => $alert->id, 'status' => 'drafted',
            'draft' => self::clean_message($call['text']), 'auditid' => $call['auditid'], 'timemodified' => time()]);
        \local_aibridge\event\nudge_drafted::fire($context->id, (int)$alert->id, [], (int)$alert->userid);
        return $call;
    }

    /**
     * A drafted message without what small models add although they were asked not to: a subject line, a closing line
     * with a placeholder for the name, quotation marks around everything.
     *
     * @param string $text
     * @return string
     */
    public static function clean_message(string $text): string {
        $text = trim(preg_replace('/^\s*(\*\*)?subject(\*\*)?\s*:.*\R/iu', '', trim($text)));
        $text = trim(preg_replace('/^"(.*)"$/su', '$1', $text));
        $lines = preg_split('/\R/u', $text);
        while (count($lines) > 1 && preg_match('/^\s*(\[[^\]]*\][\s,.]*)*$/u', end($lines))) {
            array_pop($lines);
        }
        return trim(implode("\n", $lines));
    }

    /**
     * Throws when an alert has been answered or dismissed.
     *
     * @param int $alertid
     * @return void
     * @throws \moodle_exception
     */
    private static function require_open(int $alertid): void {
        global $DB;
        if (!in_array($DB->get_field('local_aibridge_alerts', 'status', ['id' => $alertid]), ['open', 'drafted'], true)) {
            throw new \moodle_exception('erroralertclosed', 'local_aibridge');
        }
    }

    /**
     * A job of the current user.
     *
     * @param int $jobid
     * @return \stdClass
     */
    public static function get_own(int $jobid): \stdClass {
        global $DB, $USER;
        return $DB->get_record('local_aibridge_jobs', ['id' => $jobid, 'userid' => $USER->id], '*', MUST_EXIST);
    }
}
