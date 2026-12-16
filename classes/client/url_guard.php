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

namespace local_aibridge\client;

use local_aibridge\local\config;

/**
 * Outbound URL policy for model servers, Kafka-less stores and object storage.
 *
 * Self-hosted inference usually runs on private addresses, which Moodle's HTTP security blocks by default.
 * A host may therefore be called only if Moodle's own security allows it, or if the admin listed it in
 * "Allowed internal hosts". Cloud metadata endpoints are refused even when listed by mistake.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class url_guard {

    /** @var string[] Never allowed: cloud instance metadata services. */
    private const METADATA = ['169.254.169.254', 'metadata.google.internal', 'fd00:ec2::254', '100.100.100.200'];

    /**
     * Checks a URL and says whether Moodle's own security must be bypassed for it.
     *
     * @param string $url
     * @return bool True when the host is on the admin allowlist (core security is then skipped for this call).
     * @throws \moodle_exception When the URL is not allowed.
     */
    public static function check(string $url): bool {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new \moodle_exception('errorurl', 'local_aibridge', '', s($url));
        }
        if (in_array($host, self::METADATA, true) || str_starts_with($host, '169.254.')) {
            throw new \moodle_exception('errorurlblocked', 'local_aibridge', '', s($host));
        }
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        foreach (config::lines('allowedhosts') as $allowed) {
            $allowed = strtolower($allowed);
            if ($allowed === $host || $allowed === $host . ':' . $port) {
                return true;
            }
        }
        $helper = new \core\files\curl_security_helper();
        if ($helper->url_is_blocked($url)) {
            throw new \moodle_exception('errorurlblocked', 'local_aibridge', '', s($host));
        }
        return false;
    }
}
