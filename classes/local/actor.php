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

/**
 * Who did something, for audit trails and events.
 *
 * Cron and CLI scripts run as the admin account, but no person acted, so they are recorded as user 0.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class actor {

    /** @var int|null Person a background job acts for, see {@see self::run_as()}. */
    private static ?int $onbehalf = null;

    /**
     * Runs work that a person requested but cron executes, such as an AI job, on behalf of that person.
     *
     * Their request is theirs even if cron runs it, so the audit and the events name them, not user 0.
     *
     * @param int $userid
     * @param callable $work
     * @return mixed What the work returns.
     */
    public static function run_as(int $userid, callable $work) {
        $previous = self::$onbehalf;
        self::$onbehalf = $userid;
        try {
            return $work();
        } finally {
            self::$onbehalf = $previous;
        }
    }

    /**
     * The acting person, or 0 for automatic work.
     *
     * @return int
     */
    public static function id(): int {
        global $USER;
        if (self::$onbehalf !== null) {
            return self::$onbehalf;
        }
        $cli = CLI_SCRIPT && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST);
        return (isloggedin() && !isguestuser() && !$cli) ? (int)$USER->id : 0;
    }
}
