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

namespace local_aibridge\client;

/**
 * One request to a language model.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class request {
    /** @var string Fast tier: classification, summaries, short drafts. */
    public const TIER_FAST = 'fast';

    /** @var string Large tier: grading, question generation, repairs. */
    public const TIER_LARGE = 'large';

    /** @var int Seconds a draft in the background may take, also when the setting is lower because of the tutor. */
    public const BACKGROUND_TIMEOUT = 300;

    /** @var bool Whether nobody waits in front of a page. */
    public bool $background = false;

    /**
     * Constructor.
     *
     * @param string $purpose What the call is for: quiz_xml, gift, rubric, distractors, nudge, nl_query, tutor, summary.
     * @param array $messages Chat messages, each ['role' => system|user|assistant, 'content' => string].
     * @param string $tier {@see self::TIER_FAST} or {@see self::TIER_LARGE}.
     * @param bool $json Ask the model for a JSON object.
     * @param int $maxtokens
     * @param float $temperature
     * @param int $contextid Where the call happens, for audit and cache.
     * @param string $mode Pedagogical mode, see \local_aibridge\guardrails\modes.
     * @param string $question The part of the prompt somebody asked in own words. Only this part may differ from an earlier
     *      prompt whose answer is used again. Empty when the whole prompt has to be the same.
     */
    public function __construct(
        /** @var string Purpose. */
        public readonly string $purpose,
        /** @var array Messages. */
        public array $messages,
        /** @var string Tier. */
        public readonly string $tier = self::TIER_FAST,
        /** @var bool JSON output. */
        public readonly bool $json = false,
        /** @var int Maximum output tokens. */
        public readonly int $maxtokens = 1200,
        /** @var float Sampling temperature. */
        public readonly float $temperature = 0.2,
        /** @var int Context id. */
        public readonly int $contextid = 0,
        /** @var string Pedagogical mode. */
        public readonly string $mode = 'none',
        /** @var string Question in own words. */
        public readonly string $question = '',
    ) {
    }

    /**
     * Seconds to wait for the answer.
     *
     * @return int
     */
    public function timeout(): int {
        return max(5, \local_aibridge\local\config::int('timeout'), $this->background ? self::BACKGROUND_TIMEOUT : 0);
    }

    /**
     * The whole prompt as one string, for hashing and for backends without chat roles.
     *
     * @return string
     */
    public function flatten(): string {
        return implode("\n\n", array_map(static fn(array $m) => strtoupper($m['role']) . ":\n" . $m['content'], $this->messages));
    }
}
