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

use local_aibridge\local\config;

/**
 * Chooses the storage driver.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class factory {

    /** @var string[] Driver names. */
    public const DRIVERS = ['moodle_sql', 'timescaledb', 'clickhouse', 'mongodb'];

    /** @var driver|null Driver set by tests. */
    private static ?driver $override = null;

    /**
     * The configured driver.
     *
     * @param string|null $name Null for the configured one.
     * @return driver
     */
    public static function get(?string $name = null): driver {
        if (self::$override && $name === null) {
            return self::$override;
        }
        return match ($name ?? config::str('storagedriver')) {
            'timescaledb' => new timescaledb(),
            'clickhouse' => new clickhouse(),
            'mongodb' => new mongodb(),
            default => new moodle_sql(),
        };
    }

    /**
     * Replaces the driver. Only for PHPUnit.
     *
     * @param driver|null $driver
     * @return void
     */
    public static function set_for_testing(?driver $driver): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Only for PHPUnit');
        }
        self::$override = $driver;
    }
}
