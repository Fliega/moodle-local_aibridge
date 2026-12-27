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
 * Turns HTML into plain text without cutting comparisons: strip_tags() ends at the first "<", so that "p<0.05" became "p".
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class plain {
    /** @var string A tag, a closing tag or a comment. "<" before a digit, a space or "=" is text. */
    private const TAG = '~</?[a-z][^<>]*>|<![^<>]*>~i';

    /**
     * Removes tags and keeps everything else.
     *
     * @param string $text
     * @return string
     */
    public static function strip(string $text): string {
        return trim(preg_replace(self::TAG, '', $text) ?? $text);
    }

    /**
     * Makes HTML of a text that may already be HTML: every "<" that starts no tag is escaped.
     *
     * @param string $text
     * @return string
     */
    public static function escape(string $text): string {
        if (!preg_match(self::TAG, $text)) {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8', false);
        }
        return preg_replace('~<(?!/?[a-z][^<>]*>|![^<>]*>)~i', '&lt;', $text) ?? $text;
    }
}
