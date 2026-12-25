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
 * Acceptance of the AI usage policy of Moodle.
 *
 * The AI manager of Moodle does not check the acceptance itself; it leaves that to the plugin that asks. So the check
 * is made here, in the same way for a configured endpoint and for the Moodle AI provider.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class policy {
    /**
     * Whether requests can reach a language model. The mock backend returns fixed texts and sends nothing.
     *
     * @return bool
     */
    public static function required(): bool {
        foreach ([config::str('backend'), config::str('fallbackbackend')] as $backend) {
            if ($backend !== '' && $backend !== 'mock') {
                return true;
            }
        }
        return false;
    }

    /**
     * Throws when a person has not accepted the policy. Nobody (user 0) cannot have accepted it.
     *
     * The pages of the plugin recognise the error code and show the policy.
     *
     * @param int $userid
     * @return void
     * @throws \moodle_exception
     */
    public static function require_accepted(int $userid): void {
        if (self::required() && (!$userid || !\core_ai\manager::get_user_policy_status($userid))) {
            throw new \moodle_exception('errorpolicy', 'local_aibridge');
        }
    }
}
