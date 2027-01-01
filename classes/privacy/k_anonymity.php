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

namespace local_aibridge\privacy;

use local_aibridge\local\config;

/**
 * k-anonymity and optional differential privacy for aggregated results.
 *
 * Any group with fewer than k distinct learners is suppressed, so small cohorts (a seminar of three, one
 * exchange student in a programme) cannot be singled out on institutional dashboards. Optionally, Laplace noise
 * with scale 1/epsilon is added to counts of macro exports.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class k_anonymity {
    /**
     * Number of learners a figure needs. With one learner it would describe a person, so a setting below 2 counts as 2.
     *
     * @return int
     */
    public static function minimum(): int {
        return max(2, config::int('mink'));
    }

    /**
     * Suppresses rows describing fewer than k learners.
     *
     * @param array $rows Arrays or objects.
     * @param string $learnerfield Field holding the number of distinct learners of the row.
     * @param string[] $valuefields Fields to blank in suppressed rows.
     * @param int|null $k Defaults to the setting (at least 2).
     * @return array{rows: array, suppressed: int}
     */
    public static function suppress(array $rows, string $learnerfield, array $valuefields, ?int $k = null): array {
        $k = $k === null ? self::minimum() : max(2, $k);
        $suppressed = 0;
        foreach ($rows as $i => $row) {
            $isobject = is_object($row);
            $data = (array)$row;
            if ((int)($data[$learnerfield] ?? 0) < $k) {
                foreach ($valuefields as $field) {
                    $data[$field] = null;
                }
                $data[$learnerfield] = null;
                $data['suppressed'] = true;
                $suppressed++;
            } else {
                $data['suppressed'] = false;
            }
            $rows[$i] = $isobject ? (object)$data : $data;
        }
        return ['rows' => $rows, 'suppressed' => $suppressed];
    }

    /**
     * Laplace noise for a count, when epsilon is configured.
     *
     * @param float $value
     * @param float|null $epsilon Defaults to the setting; 0 disables noise.
     * @return float Noisy value, never negative.
     */
    public static function noise(float $value, ?float $epsilon = null): float {
        $epsilon ??= config::float('laplaceepsilon');
        if ($epsilon <= 0) {
            return $value;
        }
        // Inverse transform sampling of Laplace(0, 1/epsilon) from a uniform in (-0.5, 0.5).
        $u = (random_int(1, PHP_INT_MAX - 1) / PHP_INT_MAX) - 0.5;
        $noise = -(1 / $epsilon) * ($u < 0 ? -1 : 1) * log(1 - 2 * abs($u));
        return max(0.0, round($value + $noise));
    }
}
