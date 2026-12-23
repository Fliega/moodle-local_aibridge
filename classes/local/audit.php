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
 * AI disclosure log: one row per model call, and how much of a draft the teacher kept.
 *
 * Only hashes, counts and timings are stored. Prompts and answers stay out of the log, so the log can be
 * kept for years without holding learner text.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class audit {
    /**
     * Records a model call.
     *
     * @param array $data purpose, mode, provider, model, prompthash, cached, redactions, latencyms, tokensin,
     *                    tokensout, status, contextid.
     * @return int Audit id.
     */
    public static function record(array $data): int {
        global $DB;
        return (int)$DB->insert_record('local_aibridge_audit', (object)[
            'userid' => actor::id(),
            'contextid' => (int)($data['contextid'] ?? 0),
            'purpose' => \core_text::substr((string)$data['purpose'], 0, 30),
            'mode' => \core_text::substr((string)($data['mode'] ?? 'none'), 0, 30),
            'provider' => \core_text::substr((string)($data['provider'] ?? ''), 0, 30),
            'model' => \core_text::substr((string)($data['model'] ?? ''), 0, 100),
            'prompthash' => (string)($data['prompthash'] ?? ''),
            'cached' => empty($data['cached']) ? 0 : 1,
            'redactions' => (int)($data['redactions'] ?? 0),
            'latencyms' => (int)($data['latencyms'] ?? 0),
            'tokensin' => (int)($data['tokensin'] ?? 0),
            'tokensout' => (int)($data['tokensout'] ?? 0),
            'status' => (string)($data['status'] ?? 'ok'),
            'editratio' => null,
            'timecreated' => time(),
            'timesaved' => 0,
        ]);
    }

    /**
     * Notes that a teacher saved a draft, with the share of it they changed.
     *
     * @param int $auditid
     * @param string $draft What the model produced.
     * @param string $final What was saved.
     * @return float The edit ratio, 0 (kept as is) to 1 (rewritten).
     */
    public static function saved(int $auditid, string $draft, string $final): float {
        global $DB;
        $ratio = self::edit_ratio($draft, $final);
        $DB->update_record('local_aibridge_audit', (object)['id' => $auditid, 'editratio' => $ratio, 'timesaved' => time()]);
        return $ratio;
    }

    /**
     * Share of the text that differs, from similar_text on bounded input.
     *
     * @param string $draft
     * @param string $final
     * @return float
     */
    public static function edit_ratio(string $draft, string $final): float {
        // The function similar_text is quadratic; 20 000 bytes keeps it well under a second.
        $a = substr(trim($draft), 0, 20000);
        $b = substr(trim($final), 0, 20000);
        if ($a === '' && $b === '') {
            return 0.0;
        }
        similar_text($a, $b, $percent);
        return round(1 - $percent / 100, 2);
    }
}
