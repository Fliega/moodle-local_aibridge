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

namespace local_aibridge\analytics;

use local_aibridge\local\config;

/**
 * Finds learners whose activity dropped well below their own usual level.
 *
 * Each learner is compared with themselves, not with the class: an exponentially weighted moving average
 * (EWMA) of their daily events over four weeks is the baseline, the mean of the last seven days is the recent
 * level, and the Z-score uses the learner's own day-to-day variation. Learners who were barely active
 * before are left out, because a drop from almost nothing says nothing.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class anomaly_detector {
    /** @var int Baseline window in days. */
    public const BASELINE_DAYS = 28;

    /** @var int Recent window in days. */
    public const RECENT_DAYS = 7;

    /** @var float Minimum baseline in events per day for a learner to be checked. */
    public const MIN_BASELINE = 2.0;

    /**
     * Z-score of one learner.
     *
     * @param float[] $history Daily events of the baseline window, oldest first.
     * @param float[] $recent Daily events of the recent window.
     * @param float $alpha EWMA smoothing factor, 0 to 1.
     * @return array{baseline: float, recent: float, sd: float, z: float}
     */
    public static function score(array $history, array $recent, float $alpha): array {
        $history = array_values(array_map('floatval', $history));
        $recent = array_values(array_map('floatval', $recent));
        $ewma = $history[0] ?? 0.0;
        foreach ($history as $value) {
            $ewma = $alpha * $value + (1 - $alpha) * $ewma;
        }
        $mean = $history ? array_sum($history) / count($history) : 0.0;
        $variance = 0.0;
        foreach ($history as $value) {
            $variance += ($value - $mean) ** 2;
        }
        $sd = $history ? sqrt($variance / max(1, count($history) - 1)) : 0.0;
        // The recent value is a 7-day mean, so it varies by the standard error, not by the daily deviation.
        $se = max(0.5, $sd / sqrt(max(1, count($recent))));
        $recentmean = $recent ? array_sum($recent) / count($recent) : 0.0;
        $level = max($ewma, $mean);
        return ['baseline' => round($level, 2), 'recent' => round($recentmean, 2), 'sd' => round($sd, 2),
            'z' => round(($recentmean - $level) / $se, 2)];
    }

    /**
     * Tier of a Z-score, or null when it is not an anomaly.
     *
     * @param float $z
     * @param float $threshold Positive threshold, e.g. 2.
     * @return string|null watchlist or atrisk.
     */
    public static function tier(float $z, float $threshold): ?string {
        if ($z > -$threshold) {
            return null;
        }
        return $z <= -1.5 * $threshold ? 'atrisk' : 'watchlist';
    }

    /**
     * Checks one course.
     *
     * @param int $courseid
     * @param int|null $now
     * @return array{learners: int, alerts: int}
     */
    public static function run_course(int $courseid, ?int $now = null): array {
        global $DB;
        $now ??= time();
        $today = intdiv($now, DAYSECS) * DAYSECS;
        $from = $today - (self::BASELINE_DAYS + self::RECENT_DAYS) * DAYSECS;
        $daily = engagement::daily($courseid, $from, $today);
        $learners = array_flip(engagement::learners($courseid));
        $open = $DB->get_records_select_menu(
            'local_aibridge_alerts',
            "courseid = ? AND status IN ('open', 'drafted')",
            [$courseid],
            '',
            'userid, id'
        );
        $threshold = max(0.5, config::float('anomalyz'));
        $alpha = min(1.0, max(0.01, config::float('anomalyalpha')));
        $context = \context_course::instance($courseid);
        $alerts = 0;
        $checked = 0;
        foreach ($daily as $userid => $days) {
            if (!isset($learners[$userid]) || isset($open[$userid])) {
                continue;
            }
            $series = [];
            for ($d = 0; $d < self::BASELINE_DAYS + self::RECENT_DAYS; $d++) {
                $series[] = (int)($days[$d] ?? 0);
            }
            $score = self::score(
                array_slice($series, 0, self::BASELINE_DAYS),
                array_slice($series, self::BASELINE_DAYS),
                $alpha
            );
            if ($score['baseline'] < self::MIN_BASELINE) {
                continue;
            }
            $checked++;
            $tier = self::tier($score['z'], $threshold);
            if (!$tier) {
                continue;
            }
            $id = (int)$DB->insert_record('local_aibridge_alerts', (object)['courseid' => $courseid, 'userid' => $userid,
                'tier' => $tier, 'zscore' => $score['z'], 'baseline' => $score['baseline'], 'recent' => $score['recent'],
                'status' => 'open', 'draft' => null, 'auditid' => 0, 'senderid' => 0, 'timecreated' => $now,
                'timemodified' => $now]);
            \local_aibridge\event\alert_raised::fire($context->id, $id, ['tier' => $tier, 'zscore' => $score['z']], $userid);
            $alerts++;
        }
        return ['learners' => $checked, 'alerts' => $alerts];
    }

    /**
     * Checks every course with recent activity.
     *
     * @return array{courses: int, learners: int, alerts: int}
     */
    public static function run_all(): array {
        global $DB;
        $since = time() - (self::BASELINE_DAYS + self::RECENT_DAYS) * DAYSECS;
        $courses = $DB->get_fieldset_sql(
            'SELECT DISTINCT courseid FROM {local_aibridge_metrics} WHERE hourstart >= ?',
            [$since]
        );
        $stats = ['courses' => 0, 'learners' => 0, 'alerts' => 0];
        foreach ($courses as $courseid) {
            if (!$DB->record_exists('course', ['id' => $courseid, 'visible' => 1])) {
                continue;
            }
            $result = self::run_course((int)$courseid);
            $stats['courses']++;
            $stats['learners'] += $result['learners'];
            $stats['alerts'] += $result['alerts'];
        }
        if ($stats['alerts']) {
            \cache::make('local_aibridge', 'dashboards')->purge();
        }
        return $stats;
    }
}
