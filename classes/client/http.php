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
 * JSON over HTTP for model servers and HTTP-based stores, through Moodle's HTTP client.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class http {
    /** @var int Largest response accepted, 8 MB. */
    private const MAX_BYTES = 8388608;

    /** @var string[] Settings with a secret. */
    private const SECRETS = ['apikey', 'timescalepassword', 'clickhousepassword', 's3key', 's3secret'];

    /** @var callable|null Handler that answers in place of a server, for tests. */
    private static $mock = null;

    /**
     * Answers requests without a network. Only for PHPUnit.
     *
     * @param callable|null $handler Handler of Guzzle, null for real requests.
     * @return void
     */
    public static function set_handler_for_testing(?callable $handler): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('set_handler_for_testing() is only for PHPUnit');
        }
        self::$mock = $handler;
    }

    /**
     * Sends a request and returns the body.
     *
     * @param string $method
     * @param string $url
     * @param array $headers
     * @param string|null $body
     * @param int|null $timeout Seconds, defaults to the setting.
     * @return array{status: int, body: string}
     * @throws \moodle_exception On blocked URLs or transport errors. Messages never contain credentials.
     */
    public static function send(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?int $timeout = null
    ): array {
        $allowlisted = url_guard::check($url);
        // Moodle's security middleware reads its settings when the client is built, so the allowlist decision is
        // passed to the constructor; hosts not on the list keep the full core block list.
        $client = new \core\http_client(['ignoresecurity' => $allowlisted] + (self::$mock ? ['mock' => self::$mock] : []));
        try {
            $result = $client->request($method, $url, [
                'headers' => $headers,
                'body' => $body,
                'timeout' => $timeout ?? max(5, config::int('timeout')),
                'connect_timeout' => 5,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (\Throwable $e) {
            throw new \moodle_exception('errorhttp', 'local_aibridge', '', self::sanitise($e->getMessage()));
        }
        $content = (string)$result->getBody()->read(self::MAX_BYTES + 1);
        if (strlen($content) > self::MAX_BYTES) {
            throw new \moodle_exception('errorhttp', 'local_aibridge', '', 'response too large');
        }
        return ['status' => $result->getStatusCode(), 'body' => $content];
    }

    /**
     * Sends JSON and decodes the JSON answer.
     *
     * @param string $url
     * @param array $payload
     * @param array $headers
     * @param int|null $timeout Seconds, null for the setting.
     * @return array
     * @throws \moodle_exception
     */
    public static function post_json(string $url, array $payload, array $headers = [], ?int $timeout = null): array {
        // Texts from files may hold broken characters. They must not cost the whole request.
        $body = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
        $answer = self::send('POST', $url, ['Content-Type' => 'application/json'] + $headers, $body, $timeout);
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            throw new \moodle_exception(
                'errorhttp',
                'local_aibridge',
                '',
                'HTTP ' . $answer['status'] . ': ' . \core_text::substr(self::sanitise($answer['body']), 0, 200)
            );
        }
        $data = json_decode($answer['body'], true);
        if (!is_array($data)) {
            throw new \moodle_exception('errorhttp', 'local_aibridge', '', 'invalid JSON');
        }
        return $data;
    }

    /**
     * Removes anything that looks like a secret from an error message.
     *
     * @param string $message
     * @return string
     */
    public static function sanitise(string $message): string {
        // Servers repeat a wrong key in words of their own, so the known secrets are looked for first.
        foreach (self::SECRETS as $name) {
            $secret = config::str($name);
            if ($secret !== '') {
                $message = str_replace($secret, '***', $message);
            }
        }
        $message = preg_replace(
            '~(Bearer|Basic|api[_-]?key|token|password|secret)(["\']?[\s:=]+["\']?)[^\s"\']+~i',
            '$1$2***',
            $message
        ) ?? '';
        $message = preg_replace('~//[^/@\s]+@~', '//***@', $message) ?? '';
        return \core_text::substr(trim($message), 0, 240);
    }
}
