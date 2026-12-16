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

namespace local_aibridge\storage;

/**
 * A store that receives CoursePulse telemetry.
 *
 * Dashboards always read the Moodle SQL cubes; external stores receive the raw, pseudonymous event stream
 * for institutional analytics, BI tools and data science.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface driver {

    /**
     * Driver name.
     *
     * @return string
     */
    public function name(): string;

    /**
     * Whether the driver can run here (extension, settings).
     *
     * @return array{ok: bool, message: string}
     */
    public function available(): array;

    /**
     * Stores mapped events.
     *
     * @param array $events Each ['id' => outbox id, 'actor' => pseudonym, 'verb' => string, 'object' => IRI,
     *                      'courseid' => int, 'time' => int, 'statement' => array].
     * @return void
     * @throws \moodle_exception On failure; the dispatcher retries.
     */
    public function write(array $events): void;

    /**
     * Removes every event of a pseudonym.
     *
     * @param string $pseudonym
     * @return int Removed events, or -1 when the store does not report a count.
     */
    public function erase(string $pseudonym): int;

    /**
     * Creates tables or collections when missing.
     *
     * @return void
     */
    public function ensure_schema(): void;
}
