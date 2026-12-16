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

/**
 * Publishes events to Kafka through the rdkafka extension.
 *
 * Messages are keyed by the learner's pseudonym, so all events of one learner land in the same partition in
 * order. The producer is idempotent with acks=all; a batch only counts as sent after flush() succeeded.
 * Without the extension the dispatcher runs in direct mode and writes to the storage driver.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class kafka_producer {

    /** @var object|null RdKafka\Producer. */
    private ?object $producer = null;

    /** @var array Topic handles by name. */
    private array $topics = [];

    /**
     * Whether Kafka is switched on and the extension is there.
     *
     * @return bool
     */
    public static function enabled(): bool {
        return config::bool('kafkaenabled') && self::extension_loaded() && config::lines('kafkabrokers');
    }

    /**
     * Whether ext-rdkafka is loaded.
     *
     * @return bool
     */
    public static function extension_loaded(): bool {
        return extension_loaded('rdkafka') && class_exists('\\RdKafka\\Producer');
    }

    /**
     * The producer.
     *
     * @return object
     */
    private function producer(): object {
        if ($this->producer) {
            return $this->producer;
        }
        $confclass = '\\RdKafka\\Conf';
        $producerclass = '\\RdKafka\\Producer';
        $conf = new $confclass();
        $conf->set('bootstrap.servers', implode(',', config::lines('kafkabrokers')));
        $conf->set('client.id', topic_manager::prefix() . \local_aibridge\local\pseudonym::site());
        $conf->set('enable.idempotence', 'true');
        $conf->set('acks', 'all');
        $conf->set('compression.type', 'lz4');
        $conf->set('linger.ms', '20');
        $conf->set('message.timeout.ms', '15000');
        foreach (['security.protocol', 'sasl.mechanisms', 'sasl.username', 'sasl.password'] as $key) {
            $value = (string)get_config('local_aibridge', 'kafka_' . str_replace('.', '_', $key));
            if ($value !== '') {
                $conf->set($key, $value);
            }
        }
        $this->producer = new $producerclass($conf);
        return $this->producer;
    }

    /**
     * Queues one message.
     *
     * @param string $topic Full topic name.
     * @param string $key Partition key.
     * @param string|null $value Message body; null is a tombstone.
     * @return void
     */
    public function produce(string $topic, string $key, ?string $value): void {
        if (!topic_manager::valid($topic)) {
            throw new \coding_exception('Invalid topic name');
        }
        $this->topics[$topic] ??= $this->producer()->newTopic($topic);
        $this->topics[$topic]->produce(RD_KAFKA_PARTITION_UA, 0, $value, $key);
        $this->producer()->poll(0);
    }

    /**
     * Waits until every queued message is acknowledged.
     *
     * @param int $timeoutms
     * @return void
     * @throws \moodle_exception When messages are still unacknowledged.
     */
    public function flush(int $timeoutms = 15000): void {
        if (!$this->producer) {
            return;
        }
        $result = $this->producer->flush($timeoutms);
        if ($result !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            throw new \moodle_exception('errorkafka', 'local_aibridge', '', 'flush failed (' . (int)$result . ')');
        }
    }

    /**
     * Which planned topics exist on the cluster.
     *
     * @return array{ok: bool, topics: array<string, bool>, message: string}
     */
    public function health(): array {
        $out = ['ok' => false, 'topics' => [], 'message' => ''];
        try {
            $metadata = $this->producer()->getMetadata(true, null, 5000);
            $existing = [];
            foreach ($metadata->getTopics() as $topic) {
                $existing[$topic->getTopic()] = true;
            }
            foreach (topic_manager::plan() as $planned) {
                $out['topics'][$planned['name']] = isset($existing[$planned['name']]);
            }
            $out['ok'] = !in_array(false, $out['topics'], true);
        } catch (\Exception $e) {
            $out['message'] = get_class($e);
        }
        return $out;
    }
}
