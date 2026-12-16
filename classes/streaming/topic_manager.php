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

namespace local_aibridge\streaming;

use local_aibridge\local\config;
use local_aibridge\local\pseudonym;

/**
 * Kafka topic and consumer group names, isolated per site.
 *
 * Several Moodle sites can share one cluster: every name starts with the configured prefix, and consumer
 * groups also carry the site identifier. Names are validated against ^[a-z0-9_]+$ because Kafka accepts dots
 * and dashes too, and mixing them collides in its metric names.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class topic_manager {

    /** @var string[] Topic suffixes. */
    public const TOPICS = ['events_highfreq', 'events_critical', 'events_xapi', 'tombstones', 'dlq'];

    /**
     * Validated prefix.
     *
     * @return string
     * @throws \moodle_exception
     */
    public static function prefix(): string {
        $prefix = config::str('topicprefix');
        if (!self::valid($prefix)) {
            throw new \moodle_exception('errortopicprefix', 'local_aibridge');
        }
        return $prefix;
    }

    /**
     * Whether a name only uses lower-case letters, digits and underscores.
     *
     * @param string $name
     * @return bool
     */
    public static function valid(string $name): bool {
        return (bool)preg_match('/^[a-z0-9_]+$/', $name) && strlen($name) <= 200;
    }

    /**
     * Full topic name.
     *
     * @param string $suffix One of {@see self::TOPICS}.
     * @return string
     */
    public static function topic(string $suffix): string {
        if (!in_array($suffix, self::TOPICS, true)) {
            throw new \coding_exception('Unknown topic ' . $suffix);
        }
        return self::prefix() . $suffix;
    }

    /**
     * Topic of an outbox priority.
     *
     * @param string $priority highfreq, critical or tombstone.
     * @return string
     */
    public static function topic_for(string $priority): string {
        return self::topic(match ($priority) {
            'critical' => 'events_critical',
            'tombstone' => 'tombstones',
            default => 'events_highfreq',
        });
    }

    /**
     * Consumer group name for a consumer role.
     *
     * @param string $role E.g. "lakehouse", "warehouse".
     * @return string
     */
    public static function consumer_group(string $role): string {
        $name = self::prefix() . 'cg_' . pseudonym::site() . '_' . preg_replace('/[^a-z0-9_]/', '', strtolower($role));
        if (!self::valid($name)) {
            throw new \moodle_exception('errortopicprefix', 'local_aibridge');
        }
        return $name;
    }

    /**
     * Planned topics with partitions, replication and retention.
     *
     * @return array[]
     */
    public static function plan(): array {
        $day = 86400000;
        return [
            ['name' => self::topic('events_highfreq'), 'partitions' => config::int('highfreqpartitions'),
                'replication' => config::int('highfreqreplication'), 'config' => ['retention.ms' => 7 * $day]],
            ['name' => self::topic('events_critical'), 'partitions' => config::int('criticalpartitions'),
                'replication' => config::int('criticalreplication'),
                'config' => ['retention.ms' => 30 * $day, 'min.insync.replicas' => 2]],
            ['name' => self::topic('events_xapi'), 'partitions' => config::int('highfreqpartitions'),
                'replication' => config::int('highfreqreplication'), 'config' => ['retention.ms' => 7 * $day]],
            ['name' => self::topic('tombstones'), 'partitions' => 1, 'replication' => config::int('criticalreplication'),
                'config' => ['cleanup.policy' => 'compact']],
            ['name' => self::topic('dlq'), 'partitions' => 1, 'replication' => config::int('highfreqreplication'),
                'config' => ['retention.ms' => 30 * $day]],
        ];
    }

    /**
     * Commands an operator runs to create the topics (php-rdkafka has no admin API for this).
     *
     * @return string[]
     */
    public static function create_commands(): array {
        $brokers = config::lines('kafkabrokers')[0] ?? 'localhost:9092';
        $out = [];
        foreach (self::plan() as $topic) {
            $configs = '';
            foreach ($topic['config'] as $key => $value) {
                $configs .= ' --config ' . $key . '=' . $value;
            }
            $out[] = 'kafka-topics.sh --bootstrap-server ' . escapeshellarg($brokers) . ' --create --if-not-exists --topic ' .
                $topic['name'] . ' --partitions ' . (int)$topic['partitions'] . ' --replication-factor ' .
                (int)$topic['replication'] . $configs;
        }
        return $out;
    }
}
