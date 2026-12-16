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
 * Contract of every model backend.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface client_interface {

    /**
     * Backend name, for audit and settings.
     *
     * @return string
     */
    public function name(): string;

    /**
     * Runs a completion.
     *
     * @param request $request Already scrubbed of personal data.
     * @param string $model Model to use.
     * @return response
     * @throws \moodle_exception When the backend fails.
     */
    public function complete(request $request, string $model): response;

    /**
     * Embeds texts, or returns null when the backend has no embeddings.
     *
     * @param string[] $texts
     * @return array|null One float vector per text.
     */
    public function embed(array $texts): ?array;

    /**
     * Health check for the admin console.
     *
     * @return array{ok: bool, message: string}
     */
    public function health(): array;
}
