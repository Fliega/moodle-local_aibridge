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

namespace local_aibridge\lakehouse;

use local_aibridge\client\http;
use local_aibridge\local\config;

/**
 * Where Parquet archives go: a folder in moodledata, or an S3-compatible bucket (AWS S3, MinIO, Ceph).
 *
 * S3 requests are signed with AWS Signature Version 4 in plain PHP, using path-style URLs so MinIO works
 * without DNS tricks. Objects are written under a Hive-style layout
 * (logstore/day=YYYY-MM-DD/part-<first id>.parquet) that DuckDB, Spark and Trino read as a partitioned table.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class archive_store {
    /**
     * Local archive root.
     *
     * @return string
     */
    public static function local_root(): string {
        global $CFG;
        return $CFG->dataroot . '/local_aibridge/archive';
    }

    /**
     * Stores a file.
     *
     * @param string $key Relative key, e.g. logstore/day=2026-01-31/part-1.parquet.
     * @param string $path Local file to store.
     * @return string Location: a path inside the local root, or s3://bucket/key.
     */
    public static function put(string $key, string $path): string {
        self::check_key($key);
        if (config::str('archivetarget') === 's3') {
            $body = file_get_contents($path);
            self::s3('PUT', $key, $body === false ? '' : $body, 'application/vnd.apache.parquet');
            return 's3://' . config::str('s3bucket') . '/' . $key;
        }
        $target = self::local_root() . '/' . $key;
        make_writable_directory(dirname($target));
        if (!copy($path, $target)) {
            throw new \moodle_exception('errorarchivewrite', 'local_aibridge');
        }
        return $key;
    }

    /**
     * Deletes a stored file.
     *
     * @param string $location As returned by {@see self::put()}.
     * @return void
     */
    public static function delete(string $location): void {
        if (str_starts_with($location, 's3://')) {
            $key = substr($location, strlen('s3://' . config::str('s3bucket') . '/'));
            self::check_key($key);
            self::s3('DELETE', $key, '');
            return;
        }
        self::check_key($location);
        $file = self::local_root() . '/' . $location;
        if (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * Full local path of a stored file, or null for S3.
     *
     * @param string $location
     * @return string|null
     */
    public static function local_path(string $location): ?string {
        if (str_starts_with($location, 's3://')) {
            return null;
        }
        self::check_key($location);
        $file = self::local_root() . '/' . $location;
        return is_file($file) ? $file : null;
    }

    /**
     * Rejects keys that could leave the archive root.
     *
     * @param string $key
     * @return void
     */
    private static function check_key(string $key): void {
        if (!preg_match('~^[A-Za-z0-9_=./-]+$~', $key) || str_contains($key, '..') || str_starts_with($key, '/')) {
            throw new \coding_exception('Invalid archive key');
        }
    }

    /**
     * Signed S3 request.
     *
     * @param string $method
     * @param string $key
     * @param string $body
     * @param string $contenttype
     * @return array HTTP result.
     */
    public static function s3(string $method, string $key, string $body, string $contenttype = 'application/octet-stream'): array {
        $endpoint = rtrim(config::str('s3endpoint') ?: 'https://s3.' . config::str('s3region') . '.amazonaws.com', '/');
        $bucket = config::str('s3bucket');
        if ($bucket === '' || config::str('s3key') === '' || config::str('s3secret') === '') {
            throw new \moodle_exception('errornotconfigured', 'local_aibridge', '', 's3bucket');
        }
        $path = '/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $headers = self::sign($method, $endpoint, $path, $body, $contenttype, time());
        $result = http::send($method, $endpoint . $path, $headers, $method === 'GET' ? null : $body);
        if ($result['status'] >= 300) {
            throw new \moodle_exception('errorarchivewrite', 'local_aibridge', '', 'S3 HTTP ' . $result['status']);
        }
        return $result;
    }

    /**
     * AWS Signature Version 4 headers.
     *
     * @param string $method
     * @param string $endpoint
     * @param string $path Encoded path.
     * @param string $body
     * @param string $contenttype
     * @param int $time
     * @return array Headers.
     */
    public static function sign(
        string $method,
        string $endpoint,
        string $path,
        string $body,
        string $contenttype,
        int $time
    ): array {
        $region = config::str('s3region') ?: 'us-east-1';
        $host = parse_url($endpoint, PHP_URL_HOST) . (parse_url($endpoint, PHP_URL_PORT) ? ':' . parse_url(
            $endpoint,
            PHP_URL_PORT
        ) : '');
        $amzdate = gmdate('Ymd\THis\Z', $time);
        $date = gmdate('Ymd', $time);
        $payloadhash = hash('sha256', $body);
        $headers = ['content-type' => $contenttype, 'host' => $host, 'x-amz-content-sha256' => $payloadhash,
            'x-amz-date' => $amzdate];
        ksort($headers);
        $canonicalheaders = '';
        foreach ($headers as $name => $value) {
            $canonicalheaders .= $name . ':' . trim($value) . "\n";
        }
        $signed = implode(';', array_keys($headers));
        $canonical = implode("\n", [$method, $path, '', $canonicalheaders, $signed, $payloadhash]);
        $scope = "{$date}/{$region}/s3/aws4_request";
        $tosign = implode("\n", ['AWS4-HMAC-SHA256', $amzdate, $scope, hash('sha256', $canonical)]);
        $key = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac(
            'sha256',
            $region,
            hash_hmac('sha256', $date, 'AWS4' . config::str('s3secret'), true),
            true
        ), true), true);
        $signature = hash_hmac('sha256', $tosign, $key);
        unset($headers['host']);
        $headers['Authorization'] = 'AWS4-HMAC-SHA256 Credential=' . config::str('s3key') . '/' . $scope .
            ", SignedHeaders={$signed}, Signature={$signature}";
        return ['Content-Type' => $headers['content-type'], 'x-amz-content-sha256' => $payloadhash, 'x-amz-date' => $amzdate,
            'Authorization' => $headers['Authorization']];
    }
}
