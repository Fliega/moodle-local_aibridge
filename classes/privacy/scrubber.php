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
 * Removes personal data from prompts and puts it back into answers.
 *
 * Before any text leaves Moodle (even to a self-hosted model) names of the course's people, email addresses, IP
 * addresses, phone numbers, ID numbers, chosen profile fields and admin-defined patterns are replaced with tokens
 * such as [STUDENT_1] or [EMAIL_1]. The mapping lives only in this object, in memory; answers are re-hydrated
 * before they are shown to authorised users, and cached answers stay tokenised.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scrubber {
    /** @var int Names per regular expression, to stay far below PCRE limits on large courses. */
    private const NAMES_PER_PATTERN = 400;

    /** @var string Letters of names that are written without spaces, in Chinese, Japanese and Korean. */
    private const EAST_ASIAN = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u';

    /** @var array<string, string> Lower-cased value => token. */
    private array $tokens = [];

    /** @var array<string, string> Token => original value as first seen. */
    private array $originals = [];

    /** @var array<string, int> Counter per token kind. */
    private array $counters = [];

    /** @var array<string, string> Lower-cased name => kind (STUDENT or PERSON). */
    private array $names = [];

    /** @var string[] Compiled name patterns. */
    private array $namepatterns = [];

    /** @var bool Whether names come back as they were written. */
    private bool $verbatim;

    /** @var int Replacements made. */
    private int $redactions = 0;

    /**
     * Builds a scrubber, optionally knowing the people of a context.
     *
     * @param \context|null $context The course (or below) whose participants' names should be removed.
     * @param array $extra Additional people: objects with firstname, lastname, and optionally email, idnumber.
     * @param bool $verbatim Put names back as they were written instead of completing them to the full name. For
     *                       answers to learners, who may not know who else is in the course.
     */
    public function __construct(?\context $context = null, array $extra = [], bool $verbatim = false) {
        $this->verbatim = $verbatim;
        if ($context) {
            $this->load_people($context);
        }
        foreach ($extra as $person) {
            $this->add_person((object)$person, 'STUDENT');
        }
        $this->compile();
    }

    /**
     * Loads the enrolled people of the course, students marked as such.
     *
     * @param \context $context
     */
    private function load_people(\context $context): void {
        global $DB;
        $coursecontext = $context->get_course_context(false);
        if (!$coursecontext) {
            return;
        }
        $students = [];
        foreach (get_archetype_roles('student') as $role) {
            foreach (get_role_users($role->id, $coursecontext, false, 'u.id', 'u.id', false) as $user) {
                $students[(int)$user->id] = true;
            }
        }
        $fields = 'u.id, u.firstname, u.lastname, u.email, u.idnumber, u.username';
        $users = get_enrolled_users($coursecontext, '', 0, $fields, null, 0, 0, false);
        $profilefields = config::lines('scrubfields');
        $profile = [];
        if ($profilefields && $users) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'u');
            [$fieldsql, $fieldparams] = $DB->get_in_or_equal($profilefields, SQL_PARAMS_NAMED, 'f');
            $sql = "SELECT d.id, d.userid, d.data FROM {user_info_data} d JOIN {user_info_field} f ON f.id = d.fieldid
                     WHERE d.userid {$insql} AND f.shortname {$fieldsql}";
            foreach ($DB->get_records_sql($sql, $params + $fieldparams) as $row) {
                $profile[] = (string)$row->data;
            }
        }
        foreach ($users as $user) {
            $this->add_person($user, isset($students[(int)$user->id]) ? 'STUDENT' : 'PERSON');
        }
        foreach ($profile as $value) {
            if (\core_text::strlen(trim($value)) >= 3) {
                $this->names[\core_text::strtolower(trim($value))] = 'ID';
            }
        }
    }

    /**
     * Registers a person's names and identifiers.
     *
     * @param \stdClass $user
     * @param string $kind STUDENT or PERSON.
     */
    private function add_person(\stdClass $user, string $kind): void {
        $first = trim((string)($user->firstname ?? ''));
        $last = trim((string)($user->lastname ?? ''));
        $variants = [trim($first . ' ' . $last), trim($last . ', ' . $first), $last, $first];
        if (preg_match(self::EAST_ASIAN, $first . $last)) {
            // Written without a space, surname first.
            $variants[] = $last . $first;
        }
        foreach (array_filter($variants) as $name) {
            // Names under three letters ("Al", "Jo") would hit ordinary words too often.
            if (\core_text::strlen($name) < (preg_match(self::EAST_ASIAN, $name) ? 2 : 3)) {
                continue;
            }
            $this->names[\core_text::strtolower($name)] ??= $kind;
            // All variants of one person share the full name's token, and answers get the full name back.
            $this->alias(\core_text::strtolower($name), \core_text::strtolower(trim($first . ' ' . $last)));
            $this->display[\core_text::strtolower(trim($first . ' ' . $last))] ??= trim($first . ' ' . $last);
        }
        foreach (['idnumber', 'username'] as $field) {
            $value = trim((string)($user->$field ?? ''));
            if (\core_text::strlen($value) >= 4 && !ctype_alpha($value)) {
                $this->names[\core_text::strtolower($value)] = 'ID';
            }
        }
    }

    /** @var array<string, string> Lower-cased variant => lower-cased canonical full name. */
    private array $aliases = [];

    /** @var array<string, string> Full names in their original spelling, by lower-case full name. */
    private array $display = [];

    /**
     * Records that a name variant belongs to a person.
     *
     * @param string $variant
     * @param string $canonical
     */
    private function alias(string $variant, string $canonical): void {
        if ($canonical !== '') {
            $this->aliases[$variant] ??= $canonical;
        }
    }

    /**
     * Compiles name patterns, longest first so "Lena Müller" wins over "Lena".
     */
    private function compile(): void {
        // PHP turns keys of digits, such as an ID number, into integers.
        $names = array_map('strval', array_keys($this->names));
        usort($names, static fn($a, $b) => \core_text::strlen($b) <=> \core_text::strlen($a));
        $joined = array_filter($names, static fn($name) => preg_match(self::EAST_ASIAN, $name));
        foreach (array_chunk(array_diff($names, $joined), self::NAMES_PER_PATTERN) as $chunk) {
            $this->namepatterns[] = '/(?<![\p{L}\p{N}])(' . implode('|', array_map(static fn($n) => preg_quote($n, '/'), $chunk)) .
                ')(?![\p{L}\p{N}])/iu';
        }
        // These scripts have no spaces between words, so a name may stand next to other characters.
        foreach (array_chunk($joined, self::NAMES_PER_PATTERN) as $chunk) {
            $this->namepatterns[] = '/(' . implode('|', array_map(static fn($n) => preg_quote($n, '/'), $chunk)) . ')/iu';
        }
    }

    /**
     * The token for a value, created on first use.
     *
     * @param string $kind
     * @param string $value
     * @param string|null $display Text that re-hydration puts back.
     * @return string
     */
    private function token(string $kind, string $value, ?string $display = null): string {
        $key = $kind . ':' . \core_text::strtolower($value);
        if (!isset($this->tokens[$key])) {
            $this->counters[$kind] = ($this->counters[$kind] ?? 0) + 1;
            $token = '[' . $kind . '_' . $this->counters[$kind] . ']';
            $this->tokens[$key] = $token;
            $this->originals[$token] = $display ?? $value;
        }
        $this->redactions++;
        return $this->tokens[$key];
    }

    /**
     * Replaces personal data with tokens.
     *
     * @param string $text
     * @return string
     */
    public function scrub(string $text): string {
        if (!config::bool('scrubber')) {
            return $text;
        }
        $patterns = [
            'EMAIL' => '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.[\p{L}]{2,}/u',
            'URL' => '~https?://\S*(?:user/(?:profile|view)\.php|id=\d+&course=\d+)\S*~i',
            'IP' => '/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b|' .
                '\b(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}\b/i',
            'PHONE' => '/(?<![\w])(?:\+|00)\d{1,3}[\s.\-]?(?:\(?\d{1,4}\)?[\s.\-]?){2,5}\d{2,4}(?![\w])/',
        ];
        foreach ($patterns as $kind => $pattern) {
            $text = preg_replace_callback($pattern, fn($m) => $this->token($kind, $m[0]), $text) ?? $text;
        }
        foreach (config::lines('scrubpatterns') as $custom) {
            if (@preg_match($custom, '') === false) {
                continue;
            }
            $text = preg_replace_callback($custom, fn($m) => $this->token('ID', $m[0]), $text) ?? $text;
        }
        foreach ($this->namepatterns as $pattern) {
            $text = preg_replace_callback($pattern, function ($m) {
                $lower = \core_text::strtolower($m[1]);
                if ($lower === $m[1] && preg_match('/^[a-z]{3}$/', $lower) && ($this->names[$lower] ?? '') !== 'ID') {
                    // In lower case, "max" and "tom" are ordinary words.
                    return $m[0];
                }
                $kind = $this->names[$lower] ?? 'PERSON';
                $canonical = $this->aliases[$lower] ?? $lower;
                return $this->token($kind, $canonical, $this->verbatim ? $m[1]
                    : ($this->display[$canonical] ?? $m[1]));
            }, $text) ?? $text;
        }
        return $text;
    }

    /**
     * Puts the original values back into text that contains tokens.
     *
     * @param string $text
     * @return string
     */
    public function rehydrate(string $text): string {
        if (!$this->originals) {
            return $text;
        }
        return strtr($text, $this->originals);
    }

    /**
     * How many values were replaced.
     *
     * @return int
     */
    public function redactions(): int {
        return $this->redactions;
    }

    /**
     * Tokens issued, for tests and the audit.
     *
     * @return array<string, string> Token => original.
     */
    public function mapping(): array {
        return $this->originals;
    }
}
