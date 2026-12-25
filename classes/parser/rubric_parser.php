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

/**
 * Turns model output into a rubric that gradingform_rubric accepts.
 *
 * Accepts the shapes models produce in practice ({"criteria": [...]}, a bare list, "levels" as an object keyed
 * by score, "points" instead of "score") and enforces what the rubric editor enforces: every criterion has a
 * description and at least two levels, scores are numbers, levels are unique and sorted by score.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class rubric_parser {
    /** @var int Upper limit of criteria, to keep a runaway model from flooding the editor. */
    public const MAX_CRITERIA = 20;

    /** @var int Upper limit of levels per criterion. */
    public const MAX_LEVELS = 10;

    /**
     * Parses model output.
     *
     * @param string $text
     * @return array{criteria: array, errors: string[], repaired: bool}
     */
    public static function parse(string $text): array {
        $data = json_repair::decode($text, $repaired);
        $repaired = (bool)$repaired;
        if ($data === null) {
            return ['criteria' => [], 'errors' => [get_string('problemnojson', 'local_aibridge')], 'repaired' => $repaired];
        }
        $list = $data['criteria'] ?? $data['rubric']['criteria'] ?? $data['rubric'] ?? (array_is_list($data) ? $data : []);
        $criteria = [];
        $errors = [];
        foreach (array_slice((array)$list, 0, self::MAX_CRITERIA) as $i => $raw) {
            if (!is_array($raw)) {
                $errors[] = get_string('problemcriterion', 'local_aibridge', $i + 1);
                continue;
            }
            $description = json_repair::text($raw['description'] ?? $raw['criterion'] ?? $raw['name'] ?? $raw['title'] ?? '');
            $levels = [];
            foreach ((array)($raw['levels'] ?? $raw['scale'] ?? []) as $key => $level) {
                if (!is_array($level)) {
                    // Levels as pairs of score and definition.
                    $level = ['definition' => (string)$level, 'score' => $key];
                    $repaired = true;
                }
                $score = $level['score'] ?? $level['points'] ?? $level['value'] ?? null;
                $definition = json_repair::text($level['definition'] ?? $level['description'] ?? $level['label'] ?? '');
                if (!is_numeric($score) || $definition === '') {
                    continue;
                }
                $levels[(string)(float)$score] = ['definition' => $definition, 'score' => (float)$score];
            }
            ksort($levels, SORT_NUMERIC);
            $levels = array_slice(array_values($levels), 0, self::MAX_LEVELS);
            if ($description === '' || count($levels) < 2) {
                $errors[] = get_string('problemcriterionlevels', 'local_aibridge', $i + 1);
                continue;
            }
            $criteria[] = ['description' => $description, 'levels' => $levels];
        }
        return ['criteria' => $criteria, 'errors' => $errors, 'repaired' => $repaired];
    }

    /**
     * Highest reachable score.
     *
     * @param array $criteria
     * @return float
     */
    public static function max_score(array $criteria): float {
        return (float)array_sum(array_map(static fn($c) => max(array_column($c['levels'], 'score')), $criteria));
    }

    /**
     * The structure that gradingform_rubric_controller::update_definition() expects in rubric_criteria.
     *
     * @param array $criteria
     * @return array
     */
    public static function to_definition(array $criteria): array {
        $out = [];
        foreach (array_values($criteria) as $i => $criterion) {
            $levels = [];
            foreach ($criterion['levels'] as $j => $level) {
                $levels['NEWID' . $j] = ['definition' => $level['definition'], 'score' => $level['score']];
            }
            $out['NEWID' . $i] = ['description' => $criterion['description'], 'sortorder' => $i + 1, 'levels' => $levels];
        }
        return $out;
    }
}
