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
 * Stable pseudonyms for people in data that leaves Moodle.
 *
 * External stores, Kafka and Parquet archives never receive user ids, only an HMAC of the id with a secret
 * site salt. Without the salt the pseudonym cannot be turned back into a person; with it, the site can still
 * find every record of a person for erasure.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pseudonym {

    /**
     * Pseudonym of a user id; 0 (nobody, automatic) stays empty.
     *
     * @param int $userid
     * @return string
     */
    public static function of(int $userid): string {
        if ($userid <= 0) {
            return '';
        }
        $salt = (string)get_config('local_aibridge', 'pseudonymsalt');
        if ($salt === '') {
            // Installs from before the salt existed get one on first use.
            $salt = random_string(48);
            set_config('pseudonymsalt', $salt, 'local_aibridge');
        }
        return substr(hash_hmac('sha256', 'user:' . $userid, $salt), 0, 32);
    }

    /**
     * The site identifier used in topic and consumer group names.
     *
     * @return string Lower-case letters and digits only.
     */
    public static function site(): string {
        $id = preg_replace('/[^a-z0-9]/', '', strtolower((string)get_config('local_aibridge', 'siteidentifier')));
        return $id !== '' ? substr($id, 0, 20) : 'moodle';
    }
}
