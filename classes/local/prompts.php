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

use local_aibridge\client\request;
use local_aibridge\guardrails\modes;

/**
 * Builds the prompts for every purpose.
 *
 * The prompts are written for 3B to 8B models: one task, explicit format, a short example, and markers the
 * parsers and the mock provider rely on (COUNT:, TOPIC:, ANSWER:, WEAK:, COURSE:, QUESTION:, and the source
 * between <<<SOURCE and SOURCE>>>).
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class prompts {
    /** @var int Upper limit of source text in a prompt, in characters. Small models lose track beyond this. */
    public const MAX_SOURCE = 12000;

    /**
     * Wraps source text in the source markers, numbered when there are several.
     *
     * @param string[] $sources
     * @return string
     */
    public static function sources(array $sources): string {
        $out = [];
        $budget = self::MAX_SOURCE;
        foreach (array_values($sources) as $i => $source) {
            $source = trim($source);
            if ($source === '' || $budget <= 0) {
                continue;
            }
            $source = \core_text::substr($source, 0, $budget);
            $budget -= \core_text::strlen($source);
            $out[] = '<<<SOURCE' . (count($sources) > 1 ? ' S' . ($i + 1) : '') . "\n" . $source . "\nSOURCE>>>";
        }
        return implode("\n", $out);
    }

    /**
     * Quiz questions as Moodle XML.
     *
     * @param string $source
     * @param int $count
     * @param string $topic
     * @param int $contextid
     * @return request
     */
    public static function quiz_xml(string $source, int $count, string $topic, int $contextid): request {
        $user = "COUNT: {$count}\nTOPIC: {$topic}\n" . self::sources([$source]) . "\n\n" .
            "Write {$count} multiple-choice questions about the source. Each has one correct option and three plausible " .
            "wrong options based on real misconceptions. Answer only with Moodle XML:\n" .
            "<quiz><question type=\"multichoice\"><name><text>Short name</text></name><questiontext format=\"html\">" .
            "<text>Question?</text></questiontext><answer fraction=\"100\"><text>Right</text><feedback><text>Why" .
            "</text></feedback></answer><answer fraction=\"0\"><text>Wrong</text></answer></question></quiz>";
        return new request(
            'quiz_xml',
            [['role' => 'user', 'content' => $user]],
            request::TIER_LARGE,
            false,
            3000,
            0.3,
            $contextid
        );
    }

    /**
     * Quiz questions as GIFT.
     *
     * @param string $source
     * @param int $count
     * @param string $topic
     * @param int $contextid
     * @return request
     */
    public static function gift(string $source, int $count, string $topic, int $contextid): request {
        $user = "COUNT: {$count}\nTOPIC: {$topic}\n" . self::sources([$source]) . "\n\n" .
            "Write {$count} multiple-choice questions about the source in GIFT format, separated by a blank line:\n" .
            "::Capital of France::What is the capital of France? {=Paris ~Lyon ~Marseille ~Nice}\n" .
            "The four options stand between { and }, the right one after = and each wrong one after ~. " .
            "Only when one of the characters ~ = # { } : belongs to a text, write a backslash before it. No other text.";
        return new request('gift', [['role' => 'user', 'content' => $user]], request::TIER_LARGE, false, 2500, 0.3, $contextid);
    }

    /**
     * A grading rubric.
     *
     * @param string $brief Assignment description.
     * @param string $topic
     * @param int $contextid
     * @return request
     */
    public static function rubric(string $brief, string $topic, int $contextid): request {
        $user = "TOPIC: {$topic}\n" . self::sources([$brief]) . "\n\nWrite a grading rubric for this assignment with three to " .
            "six criteria and three to five levels each, scored from 0 upward. Answer only with JSON: " .
            '{"criteria":[{"description":"...","levels":[{"definition":"...","score":0}]}]}';
        return new request(
            'rubric',
            [['role' => 'user', 'content' => $user]],
            request::TIER_LARGE,
            true,
            2000,
            0.2,
            $contextid,
            modes::NONE
        );
    }

    /**
     * Replacement distractors for weak options.
     *
     * @param string $question Question text.
     * @param string $answer Correct answer.
     * @param string[] $weak Options almost nobody chose.
     * @param int $contextid
     * @return request
     */
    public static function distractors(string $question, string $answer, array $weak, int $contextid): request {
        $user = "QUESTION: " . plain::strip($question) . "\nANSWER: " . plain::strip($answer) .
            "\nWEAK: " . implode(' | ', array_map(static fn($w) => plain::strip($w), $weak)) . "\n\n" .
            "The WEAK options are almost never chosen, so they do not measure anything. Propose one replacement for " .
            "each, based on a typical misconception. It must be wrong, but plausible to a student who has not " .
            'mastered the concept. Answer only with JSON: {"distractors":[{"replaces":"...","text":"...","rationale":"..."}]}';
        return new request(
            'distractors',
            [['role' => 'user', 'content' => $user]],
            request::TIER_LARGE,
            true,
            800,
            0.4,
            $contextid
        );
    }

    /**
     * A check-in message to a learner whose activity dropped.
     *
     * @param string $learner The learner's token, e.g. [STUDENT_1].
     * @param string $course Course name.
     * @param array $facts Short factual lines: last access, missed deadlines.
     * @param int $contextid
     * @return request
     */
    public static function nudge(string $learner, string $course, array $facts, int $contextid): request {
        $user = "STUDENT: {$learner}\nCOURSE: {$course}\nFACTS:\n- " . implode("\n- ", $facts) . "\n\n" .
            "Write a short, warm check-in message from the teacher to the student, in 40 to 80 words. Begin with a greeting to " .
            "{$learner}. Say in your own words that you have seen less of the student lately and, if the facts name a missed " .
            "deadline, name that task. Ask whether everything is all right. Offer help and one concrete next step. " .
            "Write in the first person, as one person to another. Do not mention numbers, analytics, scores or monitoring. " .
            "Do not promise dates, rooms or extensions that are not in the facts. No subject line, no signature, no " .
            "placeholders in brackets, no comments about the message.";
        return new request('nudge', [['role' => 'user', 'content' => $user]], request::TIER_FAST, false, 300, 0.6, $contextid);
    }

    /**
     * Translation of a question into the analytics query spec.
     *
     * @param string $question
     * @param int $contextid
     * @return request
     */
    public static function nl_query(string $question, int $contextid): request {
        $metrics = implode(', ', \local_aibridge\analytics\nl_query_builder::METRICS);
        $groups = implode(', ', \local_aibridge\analytics\nl_query_builder::GROUPS);
        $user = "QUESTION: {$question}\n\nTranslate the question into a JSON query spec. Allowed metric: {$metrics}. " .
            "Allowed groupby: {$groups}. Answer only with JSON: " .
            '{"metric":"events","groupby":"course","window":{"days":28},"filters":{"activitytype":"quiz"},' .
            '"compare":"previous_window","order":"desc","limit":10}. Leave out keys you do not need.';
        return new request(
            'nl_query',
            [['role' => 'user', 'content' => $user]],
            request::TIER_FAST,
            true,
            300,
            0.0,
            $contextid
        );
    }

    /**
     * Tutor or hint answer for a learner.
     *
     * @param string $question The learner's question.
     * @param string[] $sources Course material.
     * @param string $mode One of {@see modes::ALL}.
     * @param int $contextid
     * @return request
     */
    public static function tutor(string $question, array $sources, string $mode, int $contextid): request {
        $user = ($sources ? self::sources($sources) . "\n\n" : '') . "Learner: " . $question;
        return new request(
            $mode === modes::HINT ? 'hint' : 'tutor',
            [['role' => 'user', 'content' => $user]],
            request::TIER_FAST,
            false,
            400,
            0.3,
            $contextid,
            $mode,
            $question
        );
    }

    /**
     * A summary of course material.
     *
     * @param string $source
     * @param int $contextid
     * @return request
     */
    public static function summary(string $source, int $contextid): request {
        $user = self::sources([$source]) . "\n\nSummarise the source in at most five sentences for a student.";
        return new request(
            'summary',
            [['role' => 'user', 'content' => $user]],
            request::TIER_FAST,
            false,
            400,
            0.2,
            $contextid
        );
    }
}
