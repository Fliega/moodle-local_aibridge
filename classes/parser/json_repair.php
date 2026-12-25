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
 * Gets a JSON value out of model output that is almost JSON.
 *
 * Compact 3B to 8B models often wrap JSON in prose or code fences, use single quotes or smart quotes, leave
 * trailing commas or comments, forget quotes around keys, or stop before the last brackets. Each problem is
 * repaired in a fixed order, and the result must still be valid JSON to be accepted.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class json_repair {
    /**
     * Decodes, repairing if needed.
     *
     * @param string $text
     * @param bool|null $repaired Set to whether a repair was needed.
     * @return array|null The decoded object or list, or null when nothing usable was found.
     */
    public static function decode(string $text, ?bool &$repaired = null): ?array {
        $repaired = false;
        $direct = json_decode(trim($text), true);
        if (is_array($direct)) {
            return $direct;
        }
        $repaired = true;
        $candidate = self::extract($text);
        if ($candidate === null) {
            return null;
        }
        foreach ([$candidate, self::fix($candidate)] as $attempt) {
            $data = json_decode($attempt, true);
            if (is_array($data)) {
                return $data;
            }
        }
        return null;
    }

    /**
     * The first JSON-looking block: inside a code fence, or from the first { or [ on.
     *
     * @param string $text
     * @return string|null
     */
    private static function extract(string $text): ?string {
        if (preg_match('/\x60{3}(?:json)?\s*(.*?)\x60{3}/is', $text, $m)) {
            $text = $m[1];
        }
        $start = strcspn($text, '{[');
        if ($start >= strlen($text)) {
            return null;
        }
        return trim(substr($text, $start));
    }

    /**
     * Applies the repairs and closes open brackets.
     *
     * @param string $json
     * @return string
     */
    private static function fix(string $json): string {
        $json = strtr($json, ["\u{201C}" => '"', "\u{201D}" => '"', "\u{2018}" => "'", "\u{2019}" => "'"]);
        // Requoting walks the text once and also drops // and /* */ comments outside strings.
        $json = self::requote($json);
        $json = preg_replace('/([{,]\s*)([A-Za-z_][A-Za-z0-9_]*)(\s*:)/', '$1"$2"$3', $json) ?? $json;
        $json = preg_replace('/,\s*([}\]])/', '$1', $json) ?? $json;
        $json = preg_replace('/\bNone\b|\bundefined\b/', 'null', $json) ?? $json;
        $json = preg_replace('/\bTrue\b/', 'true', $json) ?? $json;
        $json = preg_replace('/\bFalse\b/', 'false', $json) ?? $json;
        return self::close($json);
    }

    /**
     * Converts single-quoted strings to double-quoted ones and removes comments, outside double-quoted strings.
     *
     * @param string $json
     * @return string
     */
    private static function requote(string $json): string {
        $out = '';
        $quote = null;
        $length = strlen($json);
        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];
            if ($quote !== null) {
                if ($char === '\\' && $i + 1 < $length) {
                    $next = $json[++$i];
                    $out .= ($quote === "'" && $next === "'") ? "'" : '\\' . $next;
                    continue;
                }
                if ($char === $quote) {
                    $out .= '"';
                    $quote = null;
                    continue;
                }
                $out .= ($quote === "'" && $char === '"') ? '\\"' : $char;
                continue;
            }
            if ($char === '/' && $i + 1 < $length && ($json[$i + 1] === '/' || $json[$i + 1] === '*')) {
                $end = $json[$i + 1] === '/' ? strpos($json, "\n", $i) : strpos($json, '*/', $i + 2);
                $i = $end === false ? $length : ($json[$i + 1] === '/' ? $end - 1 : $end + 1);
                continue;
            }
            if ($char === '"' || $char === "'") {
                // An apostrophe inside a word ("don't") is not a string start.
                if ($char === "'" && $i > 0 && ctype_alpha($json[$i - 1])) {
                    $out .= $char;
                    continue;
                }
                $quote = $char;
                $out .= '"';
                continue;
            }
            $out .= $char;
        }
        return $quote !== null ? $out . '"' : $out;
    }

    /**
     * Closes brackets left open by a truncated answer, dropping a dangling key or comma.
     *
     * @param string $json
     * @return string
     */
    private static function close(string $json): string {
        $stack = [];
        $instring = false;
        $length = strlen($json);
        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];
            if ($instring) {
                if ($char === '\\') {
                    $i++;
                } else if ($char === '"') {
                    $instring = false;
                }
                continue;
            }
            if ($char === '"') {
                $instring = true;
            } else if ($char === '{' || $char === '[') {
                $stack[] = $char === '{' ? '}' : ']';
            } else if (($char === '}' || $char === ']') && $stack) {
                array_pop($stack);
                if (!$stack) {
                    // Ignore anything after the first complete value (prose after the JSON).
                    return substr($json, 0, $i + 1);
                }
            }
        }
        if ($instring) {
            $json .= '"';
        }
        $json = rtrim($json);
        $json = preg_replace('/,\s*"[^"]*"\s*:?\s*$|[,:]\s*$/', '', $json) ?? $json;
        return $json . implode('', array_reverse($stack));
    }

    /**
     * A decoded value as trimmed text. Models sometimes answer with a list or an object where text belongs.
     *
     * @param mixed $value
     * @return string Empty when the value is not a single value.
     */
    public static function text(mixed $value): string {
        return is_scalar($value) ? trim((string)$value) : '';
    }
}
