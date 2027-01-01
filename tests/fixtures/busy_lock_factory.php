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

namespace local_aibridge;

/**
 * Lock factory that lets another request finish its work before the lock is handed out.
 *
 * @package    local_aibridge
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class busy_lock_factory extends \core\lock\installation_lock_factory {
    /** @var \Closure|null What the other request does while this one waits. */
    public static ?\Closure $other = null;

    /**
     * Also available on an installed site.
     *
     * @return bool
     */
    public function is_available() {
        return true;
    }

    /**
     * Runs the other request first, then hands out the lock.
     *
     * @param string $resource Resource identifier.
     * @param int $timeout Seconds to wait.
     * @param int $maxlifetime Seconds the lock may be held.
     * @return \core\lock\lock|bool
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        $other = self::$other;
        self::$other = null;
        if ($other) {
            $other();
        }
        return parent::get_lock($resource, $timeout, $maxlifetime);
    }
}
