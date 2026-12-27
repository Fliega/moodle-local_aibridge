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

namespace local_aibridge\parser;

use local_aibridge\local\plain;

/**
 * Reads replacement distractors proposed for a weak quiz option.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class distractor_parser {
    /**
     * Parses model output.
     *
     * A proposal is dropped when it repeats the correct answer or another option, because a second correct
     * answer is worse than a weak distractor.
     *
     * @param string $text
     * @param string $correct The correct answer.
     * @param string[] $existing Options that stay in the question.
     * @return array{distractors: array, errors: string[], repaired: bool}
     */
    public static function parse(string $text, string $correct, array $existing = []): array {
        $data = json_repair::decode($text, $repaired);
        $list = $data['distractors'] ?? (is_array($data) && array_is_list($data) ? $data : []);
        $taken = array_map(static fn($t) => \core_text::strtolower(plain::strip((string)$t)), [$correct, ...$existing]);
        $out = [];
        $errors = [];
        foreach ((array)$list as $item) {
            $item = is_array($item) ? $item : ['text' => (string)$item];
            $textvalue = plain::strip(json_repair::text($item['text'] ?? $item['distractor'] ?? ''));
            $key = \core_text::strtolower($textvalue);
            if ($textvalue === '' || in_array($key, $taken, true)) {
                $errors[] = $textvalue === '' ? get_string('problemdistractorempty', 'local_aibridge')
                    : get_string('problemdistractorduplicate', 'local_aibridge', $textvalue);
                continue;
            }
            $taken[] = $key;
            $out[] = ['replaces' => json_repair::text($item['replaces'] ?? ''), 'text' => $textvalue,
                'rationale' => json_repair::text($item['rationale'] ?? '')];
        }
        return ['distractors' => $out, 'errors' => $errors, 'repaired' => (bool)$repaired || $data === null];
    }
}
