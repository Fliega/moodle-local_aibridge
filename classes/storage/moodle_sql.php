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
 * The default store: nothing beyond the Moodle database.
 *
 * Aggregated cubes in local_aibridge_metrics are kept up to date by the dispatcher whatever the driver; with
 * this driver no raw event stream is kept outside the outbox.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moodle_sql implements driver {

    /**
     * Name.
     *
     * @return string
     */
    public function name(): string {
        return 'moodle_sql';
    }

    /**
     * Always available.
     *
     * @return array
     */
    public function available(): array {
        return ['ok' => true, 'message' => ''];
    }

    /**
     * Nothing to write: the cubes are the store.
     *
     * @param array $events
     * @return void
     */
    public function write(array $events): void {
    }

    /**
     * Cubes are erased by user id in {@see \local_aibridge\privacy\erasure}.
     *
     * @param string $pseudonym
     * @return int
     */
    public function erase(string $pseudonym): int {
        return 0;
    }

    /**
     * Tables come from install.xml.
     *
     * @return void
     */
    public function ensure_schema(): void {
    }
}
