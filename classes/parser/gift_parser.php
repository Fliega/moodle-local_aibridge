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
 * Reads GIFT written by a language model and repairs the usual mistakes.
 *
 * Small models forget escapes, drop the closing brace, put the answer block on its own line, use "*" or "-"
 * bullets instead of "=" and "~", or mark the correct option with "(correct)". Each question is repaired on its
 * own, so one broken question does not lose the rest. The result goes through the same validation as Moodle XML.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class gift_parser {
    /**
     * Parses model output.
     *
     * @param string $text
     * @return array{questions: array, errors: string[], repaired: bool}
     */
    public static function parse(string $text): array {
        $repaired = false;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (preg_match('/\x60{3}(?:gift|text)?\s*\n(.*?)\x60{3}/si', $text, $m)) {
            $text = $m[1];
            $repaired = true;
        }
        // Comments are allowed in GIFT, but models also use them for chatter.
        $text = preg_replace('~^\s*//.*$~m', '', $text);

        $questions = [];
        $errors = [];
        foreach (self::blocks($text, $repaired) as $block) {
            [$raw, $fixed] = self::read_block($block);
            $repaired = $repaired || $fixed;
            if ($raw === null && !str_contains($block, '{')) {
                // Prose around the questions ("Here are your questions:") is not a broken question.
                continue;
            }
            if ($raw === null) {
                $errors[] = get_string(
                    'problemunreadable',
                    'local_aibridge',
                    \core_text::substr(trim($block), 0, 60)
                );
                continue;
            }
            [$question, $error] = moodle_xml_parser::validate($raw);
            if ($question) {
                $questions[] = $question;
            } else {
                $errors[] = $error;
            }
        }
        return ['questions' => $questions, 'errors' => $errors, 'repaired' => $repaired];
    }

    /**
     * Splits the text into questions: blank lines separate them, but not inside an answer block.
     *
     * @param string $text
     * @param bool $repaired Set when a missing closing brace was added.
     * @return string[]
     */
    private static function blocks(string $text, bool &$repaired): array {
        $blocks = [];
        $current = '';
        $depth = 0;
        foreach (explode("\n", $text) as $line) {
            if (trim($line) === '' && $depth === 0) {
                if (trim($current) !== '') {
                    $blocks[] = $current;
                }
                $current = '';
                continue;
            }
            // A new "::Title::" starts a question, also without a blank line or the "}" of the one before.
            if (trim($current) !== '' && preg_match('/^\s*::[^:]+::/', $line)) {
                $blocks[] = $current . ($depth > 0 ? '}' : '');
                $current = '';
                $depth = 0;
                $repaired = true;
            }
            $current .= ($current === '' ? '' : "\n") . $line;
            $depth += self::count_unescaped($line, '{') - self::count_unescaped($line, '}');
            $depth = max(0, $depth);
        }
        if (trim($current) !== '') {
            $blocks[] = $current . str_repeat('}', $depth);
            $repaired = $repaired || $depth > 0;
        }
        return $blocks;
    }

    /**
     * Number of unescaped occurrences of a character.
     *
     * @param string $line
     * @param string $char
     * @return int
     */
    private static function count_unescaped(string $line, string $char): int {
        return preg_match_all('/(?<!\\\\)' . preg_quote($char, '/') . '/', $line);
    }

    /**
     * Reads one question.
     *
     * @param string $block
     * @return array{0: array|null, 1: bool} Raw question for validation, and whether a repair was needed.
     */
    private static function read_block(string $block): array {
        $fixed = false;
        $block = trim($block);
        $name = '';
        if (preg_match('/^::(.*?)::/s', $block, $m)) {
            $name = self::unescape($m[1]);
            $block = substr($block, strlen($m[0]));
        }
        $block = preg_replace('/^\[(html|moodle|plain|markdown)\]/', '', ltrim($block));

        if ($name !== '' && !str_contains($block, '{') && preg_match('/\s\\\\?[=~](?=\S)/', $block, $m, PREG_OFFSET_CAPTURE)) {
            // Small models leave out the braces and escape the signs: "::Title::Question? \=right \~wrong".
            $body = preg_replace('/(\s)\\\\([=~])(?=\S)/', '$1$2', substr($block, $m[0][1]));
            $block = substr($block, 0, $m[0][1]) . ' {' . $body . '}';
            $fixed = true;
        }
        $open = self::find_unescaped($block, '{');
        if ($open === null) {
            // Without braces only bullet lists can be saved: "Stem\n* right\n- wrong".
            [$raw, $ok] = self::from_bullets($name, $block);
            return [$ok ? $raw : null, true];
        }
        $close = self::find_unescaped($block, '}', $open);
        if ($close === null) {
            $block .= '}';
            $close = strlen($block) - 1;
            $fixed = true;
        }
        $stem = trim(substr($block, 0, $open) . ' ' . substr($block, $close + 1));
        $body = trim(substr($block, $open + 1, $close - $open - 1));

        $raw = ['type' => 'multichoice', 'name' => $name, 'questiontext' => self::unescape($stem),
            'generalfeedback' => '', 'single' => true, 'answers' => []];
        if (preg_match('/^####\s*(.*)$/s', $body, $m) || $body === '') {
            $raw['type'] = 'essay';
            return [$raw, $fixed];
        }
        $lower = strtolower(trim(preg_replace('/#.*$/s', '', $body)));
        if (in_array($lower, ['t', 'true', 'f', 'false'], true)) {
            $raw['type'] = 'truefalse';
            $truth = $lower[0] === 't';
            $raw['answers'] = [['text' => $truth ? 'true' : 'false', 'fraction' => 100.0, 'feedback' => '']];
            return [$raw, $fixed];
        }
        if (!preg_match('/(?<!\\\\)[=~]/', $body) && preg_match('/^\s*[*\-]\s/m', $body)) {
            $body = preg_replace_callback('/^\s*([*\-])\s*(.*)$/m', static fn($m) =>
                ($m[1] === '*' ? '=' : '~') . $m[2], $body);
            $fixed = true;
        }
        $parts = preg_split('/(?<!\\\\)(?=[=~])/', $body, -1, PREG_SPLIT_NO_EMPTY);
        $hastilde = false;
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '' || !in_array($part[0], ['=', '~'], true)) {
                continue;
            }
            $sign = $part[0];
            $hastilde = $hastilde || $sign === '~';
            $part = substr($part, 1);
            $fraction = $sign === '=' ? 100.0 : 0.0;
            if (preg_match('/^%(-?\d+(?:\.\d+)?)%/', $part, $m)) {
                $fraction = (float)$m[1];
                $part = substr($part, strlen($m[0]));
            }
            [$answer, $feedback] = array_pad(preg_split('/(?<!\\\\)#/', $part, 2), 2, '');
            $answer = trim($answer);
            if (preg_match('/\s*\((correct|richtig|right)\)\s*$/i', $answer)) {
                $answer = preg_replace('/\s*\((correct|richtig|right)\)\s*$/i', '', $answer);
                $fraction = 100.0;
                $fixed = true;
            }
            $raw['answers'][] = ['text' => self::unescape($answer), 'fraction' => $fraction,
                'feedback' => self::unescape(trim($feedback))];
        }
        if (!$hastilde && $raw['answers']) {
            $raw['type'] = 'shortanswer';
        }
        return [$raw, $fixed];
    }

    /**
     * Saves a question written as a bullet list.
     *
     * @param string $name
     * @param string $block
     * @return array{0: array, 1: bool}
     */
    private static function from_bullets(string $name, string $block): array {
        $lines = explode("\n", $block);
        $stem = [];
        $answers = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*([*\-=~])\s*(.+)$/', $line, $m)) {
                $correct = in_array($m[1], ['*', '='], true) || preg_match('/\((correct|richtig)\)\s*$/i', $m[2]);
                $answers[] = ['text' => trim(preg_replace('/\((correct|richtig)\)\s*$/i', '', $m[2])),
                    'fraction' => $correct ? 100.0 : 0.0, 'feedback' => ''];
            } else if (!$answers) {
                $stem[] = trim($line);
            }
        }
        $raw = ['type' => 'multichoice', 'name' => $name, 'questiontext' => trim(implode(' ', $stem)),
            'generalfeedback' => '', 'single' => true, 'answers' => $answers];
        return [$raw, count($answers) >= 2];
    }

    /**
     * Position of the first unescaped character at or after an offset.
     *
     * @param string $text
     * @param string $char
     * @param int $from
     * @return int|null
     */
    private static function find_unescaped(string $text, string $char, int $from = 0): ?int {
        $length = strlen($text);
        for ($i = $from; $i < $length; $i++) {
            if ($text[$i] === '\\') {
                $i++;
                continue;
            }
            if ($text[$i] === $char) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Removes GIFT escapes.
     *
     * @param string $text
     * @return string
     */
    private static function unescape(string $text): string {
        return trim(preg_replace('/\\\\([~=#{}:\\\\])/', '$1', str_replace('\\n', "\n", $text)));
    }

    /**
     * Writes questions as GIFT.
     *
     * @param array $questions Validated questions.
     * @return string
     */
    public static function write(array $questions): string {
        $escape = static fn(string $t) => addcslashes(str_replace("\n", ' ', $t), '~=#{}:');
        $out = [];
        foreach ($questions as $q) {
            $head = '::' . $escape($q['name']) . '::' . $escape(\local_aibridge\local\plain::strip($q['questiontext']));
            switch ($q['type']) {
                case 'essay':
                    $out[] = $head . ' {}';
                    break;
                case 'truefalse':
                    $out[] = $head . ' {' . ($q['answers'][0]['fraction'] > 0 ? 'TRUE' : 'FALSE') . '}';
                    break;
                default:
                    $options = [];
                    foreach ($q['answers'] as $a) {
                        $sign = $q['type'] === 'shortanswer' ? '=' : ($a['fraction'] >= 100 ? '=' : '~');
                        $weight = ($sign === '~' && $a['fraction'] != 0) || ($sign === '=' && $a['fraction'] < 100)
                            ? '%' . rtrim(rtrim(sprintf('%.5f', $a['fraction']), '0'), '.') . '%' : '';
                        $options[] = $sign . $weight . $escape($a['text']) .
                            ($a['feedback'] !== '' ? '#' . $escape($a['feedback']) : '');
                    }
                    $out[] = $head . " {\n\t" . implode("\n\t", $options) . "\n}";
            }
        }
        return implode("\n\n", $out) . "\n";
    }
}
