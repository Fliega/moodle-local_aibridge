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

namespace local_aibridge\guardrails;

use local_aibridge\client\request;
use local_aibridge\local\plain;

/**
 * Pedagogical modes: system prompts that bound what the model may do, and checks on what it returned.
 *
 * The prompt alone does not make a small model obey, so every mode also has an output check. A tutor answer
 * that gives away the solution is replaced by a safe fallback rather than shown.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class modes {
    /** @var string No extra rules. */
    public const NONE = 'none';

    /** @var string Ask guiding questions, never give the answer. */
    public const SOCRATIC = 'socratic_tutor';

    /** @var string One hint at a time. */
    public const HINT = 'hint_only';

    /** @var string Score strictly against a rubric, with evidence. */
    public const RUBRIC = 'rubric_evaluator';

    /** @var string Answer only from the given sources, with citations. */
    public const CITATION = 'citation_strict';

    /** @var string[] All modes. */
    public const ALL = [self::NONE, self::SOCRATIC, self::HINT, self::RUBRIC, self::CITATION];

    /**
     * System prompt of a mode.
     *
     * @param string $mode
     * @return string
     */
    public static function system_prompt(string $mode): string {
        $common = 'Placeholders like [STUDENT_1] or [EMAIL_2] stand for personal data. Keep them exactly as written and ' .
            'never guess what they stand for.';
        return match ($mode) {
            self::SOCRATIC => "You are a Socratic tutor. Never state the final answer, a full solution or the correct option. " .
                "Reply with one or two short guiding questions that help the learner take the next step themselves. " .
                "If the learner asks for the answer, explain kindly that you will help them find it. {$common}",
            self::HINT => "Give exactly one short hint, at most two sentences. Do not solve the task and do not name the " .
                "correct option. {$common}",
            self::RUBRIC => "You evaluate work strictly against the rubric provided. For every criterion pick one level, quote " .
                "the evidence from the work, and answer as JSON {\"criteria\":[{\"criterion\":..., \"level\":..., " .
                "\"score\":..., \"evidence\":...}], \"comment\":...}. A teacher reviews every result. {$common}",
            self::CITATION => "Answer only from the numbered sources between <<<SOURCE and SOURCE>>>. Cite every statement " .
                "as [S1], [S2]. If the sources do not contain the answer, say \"The course material does not cover this.\" " .
                "{$common}",
            default => "You help teachers on a Moodle learning platform. Be accurate and concise. {$common}",
        };
    }

    /**
     * Adds the system prompt of the request's mode in front of its messages.
     *
     * @param request $request
     * @return void
     */
    public static function apply(request $request): void {
        $system = self::system_prompt($request->mode);
        if ($request->messages && ($request->messages[0]['role'] ?? '') === 'system') {
            $request->messages[0]['content'] = $system . "\n\n" . $request->messages[0]['content'];
        } else {
            array_unshift($request->messages, ['role' => 'system', 'content' => $system]);
        }
    }

    /**
     * Checks the model output against its mode.
     *
     * @param string $mode
     * @param string $output Model output.
     * @param string[] $secrets Text that must not appear: correct answers, solutions.
     * @return array{ok: bool, text: string, reason: string}
     */
    public static function check(string $mode, string $output, array $secrets = []): array {
        $plain = \core_text::strtolower(plain::strip($output));
        foreach ($secrets as $secret) {
            $secret = \core_text::strtolower(plain::strip((string)$secret));
            // Very short answers ("A", "5") appear in harmless text; only longer ones count as a leak.
            if (
                \core_text::strlen($secret) >= 3 && in_array($mode, [self::SOCRATIC, self::HINT], true) &&
                    preg_match('/(?<![\p{L}\p{N}])' . preg_quote($secret, '/') . '(?![\p{L}\p{N}])/u', $plain)
            ) {
                return ['ok' => false, 'text' => get_string('guardrailfallback', 'local_aibridge'), 'reason' => 'answerleak'];
            }
        }
        switch ($mode) {
            case self::HINT:
                $sentences = preg_split('/(?<=[.!?])\s+/', trim($output), -1, PREG_SPLIT_NO_EMPTY);
                if (count($sentences) > 2) {
                    return ['ok' => true, 'text' => implode(' ', array_slice($sentences, 0, 2)), 'reason' => 'trimmed'];
                }
                break;
            case self::SOCRATIC:
                if (!str_contains($output, '?')) {
                    return ['ok' => false, 'text' => get_string('guardrailfallback', 'local_aibridge'), 'reason' => 'noquestion'];
                }
                break;
            case self::CITATION:
                if (!preg_match('/\[S\d+\]/', $output) && !str_contains($plain, 'does not cover')) {
                    return ['ok' => false, 'text' => get_string('guardrailnocitation', 'local_aibridge'),
                        'reason' => 'nocitation'];
                }
                break;
        }
        return ['ok' => true, 'text' => $output, 'reason' => ''];
    }
}
