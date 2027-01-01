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
 * OpenAI-compatible HTTP backend: Ollama, vLLM, llama.cpp server, LocalAI, LM Studio and hosted services.
 *
 * Uses /v1/chat/completions and /v1/embeddings. The API key is optional (most self-hosted servers need none) and
 * never appears in logs or error messages.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class openai_compatible_client implements client_interface {
    /** @var int Seconds to wait for an embedding. Without one, only the lookup of similar questions is skipped. */
    private const EMBED_TIMEOUT = 10;

    /** @var string Base URL without the /v1 suffix. */
    private string $base;

    /** @var string Access key. */
    private string $apikey;

    /**
     * Constructor.
     *
     * @param string|null $endpoint Defaults to the setting.
     * @param string|null $apikey Defaults to the setting.
     */
    public function __construct(?string $endpoint = null, ?string $apikey = null) {
        $base = rtrim($endpoint ?? config::str('endpoint'), '/');
        $this->base = preg_replace('~/v1$~', '', $base) ?? $base;
        $this->apikey = $apikey ?? config::str('apikey');
    }

    /**
     * Name.
     *
     * @return string
     */
    public function name(): string {
        return 'openai';
    }

    /**
     * Headers with the optional key.
     *
     * @return array
     */
    private function headers(): array {
        return $this->apikey !== '' ? ['Authorization' => 'Bearer ' . $this->apikey] : [];
    }

    /**
     * Chat completion.
     *
     * @param request $request
     * @param string $model
     * @return response
     */
    public function complete(request $request, string $model): response {
        $payload = [
            'model' => $model,
            'messages' => array_map(static fn(array $m) => ['role' => $m['role'], 'content' => $m['content']], $request->messages),
            'temperature' => $request->temperature,
            'max_tokens' => $request->maxtokens,
            'stream' => false,
        ];
        if ($request->json) {
            $payload['response_format'] = ['type' => 'json_object'];
        }
        $start = microtime(true);
        $data = http::post_json($this->base . '/v1/chat/completions', $payload, $this->headers(), $request->timeout());
        $text = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($text)) {
            throw new \moodle_exception('errorhttp', 'local_aibridge', '', 'no completion in response');
        }
        return new response(
            $text,
            $this->name(),
            is_string($data['model'] ?? null) ? $data['model'] : $model,
            (int)($data['usage']['prompt_tokens'] ?? 0),
            (int)($data['usage']['completion_tokens'] ?? 0),
            (int)round((microtime(true) - $start) * 1000)
        );
    }

    /**
     * Embeddings.
     *
     * @param string[] $texts
     * @return array|null
     */
    public function embed(array $texts): ?array {
        $model = config::str('embedmodel');
        if ($model === '' || !$texts) {
            return null;
        }
        $data = http::post_json(
            $this->base . '/v1/embeddings',
            ['model' => $model, 'input' => array_values($texts)],
            $this->headers(),
            self::EMBED_TIMEOUT
        );
        $vectors = [];
        foreach (is_array($data['data'] ?? null) ? $data['data'] : [] as $row) {
            $vectors[(int)($row['index'] ?? count($vectors))] = array_map('floatval', $row['embedding'] ?? []);
        }
        ksort($vectors);
        return count($vectors) === count($texts) ? array_values($vectors) : null;
    }

    /**
     * Lists models to prove the server answers.
     *
     * @return array
     */
    public function health(): array {
        try {
            $answer = http::send('GET', $this->base . '/v1/models', $this->headers(), null, 10);
            if ($answer['status'] !== 200) {
                return ['ok' => false, 'message' => 'HTTP ' . $answer['status']];
            }
            $data = json_decode($answer['body'], true);
            // The page of a proxy or of another program also comes with status 200. A server without a model sends null.
            if (!is_array($data) || !array_key_exists('data', $data) || !is_array($data['data'] ?? [])) {
                return ['ok' => false, 'message' => get_string('errorhttp', 'local_aibridge', 'invalid JSON')];
            }
            $ids = array_filter(array_column($data['data'] ?? [], 'id'), 'is_string');
            return ['ok' => true, 'message' =>
                get_string('health_models', 'local_aibridge', implode(', ', array_slice($ids, 0, 8)) ?: '-')];
        } catch (\moodle_exception $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
