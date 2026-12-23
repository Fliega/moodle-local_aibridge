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

/**
 * Finds names of people of this site in a short text.
 *
 * Used for questions about a category or the whole site, where no course says whose names have to be replaced and
 * loading every account would take too long.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class name_finder {
    /** @var int Longest text that is searched, in characters. */
    private const MAX_CHARS = 1000;

    /** @var int Most words of one first name or surname, as in "van der Berg". */
    private const MAX_WORDS = 3;

    /** @var int Shortest name that is looked up; shorter ones hit ordinary words too often. */
    private const MIN_LENGTH = 3;

    /**
     * Names in the text that belong to an account, in the form the scrubber takes.
     *
     * A name written in lower case, or at the start of the text, counts only when first name and surname of the same
     * person occur. Otherwise surnames such as "Day" or "Best" would turn ordinary words into placeholders.
     *
     * @param string $text
     * @return \stdClass[] Objects with firstname and lastname.
     */
    public static function people(string $text): array {
        global $DB;
        $phrases = self::phrases(\core_text::substr($text, 0, self::MAX_CHARS));
        if (!$phrases) {
            return [];
        }
        [$firstsql, $firstparams] = $DB->get_in_or_equal(array_map('strval', array_keys($phrases)), SQL_PARAMS_NAMED, 'f');
        [$lastsql, $lastparams] = $DB->get_in_or_equal(array_map('strval', array_keys($phrases)), SQL_PARAMS_NAMED, 'l');
        $sql = "SELECT DISTINCT firstname, lastname
                  FROM {user}
                 WHERE deleted = 0 AND (LOWER(firstname) {$firstsql} OR LOWER(lastname) {$lastsql})";
        $names = [];
        $rows = $DB->get_recordset_sql($sql, $firstparams + $lastparams);
        foreach ($rows as $row) {
            $found = array_filter(
                [\core_text::strtolower(trim($row->firstname)), \core_text::strtolower(trim($row->lastname))],
                static fn($name) => isset($phrases[$name])
            );
            foreach ($found as $name) {
                if (count($found) === 2 || $phrases[$name]) {
                    $names[$name] = (object)['firstname' => '', 'lastname' => $name];
                }
            }
        }
        $rows->close();
        return array_values($names);
    }

    /**
     * Phrases of the text that could be a first name or a surname.
     *
     * @param string $text
     * @return bool[] Lower-cased phrase => whether it looks like a name: a capital letter, not at the start of the text.
     */
    private static function phrases(string $text): array {
        preg_match_all('/[\p{L}\p{M}][\p{L}\p{M}\'’.\-]*/u', $text, $matches);
        $words = array_map(static fn($word) => rtrim($word, ".'’-"), $matches[0]);
        $phrases = [];
        foreach (array_keys($words) as $start) {
            for ($length = 1; $length <= self::MAX_WORDS && $start + $length <= count($words); $length++) {
                $phrase = implode(' ', array_slice($words, $start, $length));
                // The possessive form "Müller's" stands for Müller.
                foreach (array_unique([$phrase, preg_replace('/[\'’]s$/u', '', $phrase)]) as $form) {
                    if (\core_text::strlen($form) < self::MIN_LENGTH) {
                        continue;
                    }
                    $key = \core_text::strtolower($form);
                    $phrases[$key] = ($phrases[$key] ?? false) || ($start > 0 && preg_match('/\p{Lu}/u', $form) === 1);
                }
            }
        }
        return $phrases;
    }
}
