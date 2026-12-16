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
 * A model answer.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class response {

    /**
     * Constructor.
     *
     * @param string $text
     * @param string $provider
     * @param string $model
     * @param int $tokensin
     * @param int $tokensout
     * @param int $latencyms
     * @param bool $cached
     */
    public function __construct(
        /** @var string Generated text. */
        public string $text,
        /** @var string Provider name. */
        public readonly string $provider,
        /** @var string Model name. */
        public readonly string $model,
        /** @var int Prompt tokens. */
        public readonly int $tokensin = 0,
        /** @var int Output tokens. */
        public readonly int $tokensout = 0,
        /** @var int Time taken. */
        public int $latencyms = 0,
        /** @var bool Served from the cache. */
        public bool $cached = false,
    ) {
    }
}
