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

use local_aibridge\cache\semantic_cache;
use local_aibridge\guardrails\modes;
use local_aibridge\local\audit;
use local_aibridge\local\config;
use local_aibridge\local\policy;
use local_aibridge\privacy\scrubber;

/**
 * The single way into a language model.
 *
 * Every call takes the same path: acceptance of the AI policy, rate limit, personal data scrubbed into tokens,
 * pedagogical mode applied, cache, model chosen by tier, fallback backend on failure, mode check on the output,
 * tokens put back, audit row and event. Nothing else in the plugin talks to a backend.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class router {
    /** @var string[] Backends an admin can choose. */
    public const BACKENDS = ['mock', 'openai', 'core_ai'];

    /** @var client_interface[] Clients by backend name, for tests. */
    private static array $override = [];

    /**
     * Client of a backend.
     *
     * @param string $backend
     * @return client_interface
     */
    public static function client(string $backend): client_interface {
        if (isset(self::$override[$backend])) {
            return self::$override[$backend];
        }
        return match ($backend) {
            'openai' => new openai_compatible_client(),
            'core_ai' => new core_ai_client(),
            default => new mock_provider(),
        };
    }

    /**
     * Replaces a backend's client. Only for PHPUnit.
     *
     * @param string $backend
     * @param client_interface|null $client Null restores the real one.
     * @return void
     */
    public static function set_client_for_testing(string $backend, ?client_interface $client): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('set_client_for_testing() is only for PHPUnit');
        }
        if ($client) {
            self::$override[$backend] = $client;
        } else {
            unset(self::$override[$backend]);
        }
    }

    /**
     * Model name of a tier.
     *
     * @param string $tier
     * @return string
     */
    public static function model(string $tier): string {
        return $tier === request::TIER_LARGE ? config::str('largemodel') : config::str('fastmodel');
    }

    /**
     * Who wrote an answer, for the people who read it: the model, or the name of the backend where no model is known.
     *
     * The name of the interface, "openai", would say that a model on a server of the institution came from that company.
     *
     * @param string $backend
     * @param string $model
     * @return string
     */
    public static function label(string $backend, string $model): string {
        if ($backend === 'openai' && $model !== '') {
            return $model;
        }
        return in_array($backend, self::BACKENDS, true) ? get_string('backend_' . $backend, 'local_aibridge') : $backend;
    }

    /**
     * Throws when the user has used up their calls for this hour.
     *
     * @param int $userid
     * @return void
     * @throws \moodle_exception
     */
    public static function check_rate(int $userid): void {
        $limit = config::int('ratelimit');
        if ($limit <= 0 || !$userid) {
            return;
        }
        // The session is closed by now, so several requests of one person can count at the same moment.
        $lock = \core\lock\lock_config::get_lock_factory('local_aibridge')->get_lock('rate' . $userid, 10);
        try {
            $cache = \cache::make('local_aibridge', 'ratelimit');
            $key = $userid . '_' . intdiv(time(), HOURSECS);
            $used = (int)$cache->get($key);
            if ($used >= $limit) {
                throw new \moodle_exception('errorratelimit', 'local_aibridge', '', $limit);
            }
            $cache->set($key, $used + 1);
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * Runs a request.
     *
     * @param request $request
     * @param array $options scrubcontext (\context|null), people (extra people to scrub), secrets (text a tutor
     *                       must not reveal), nocache (bool), verbatim (bool, answers repeat names as typed).
     * @return array{text: string, raw: string, auditid: int, provider: string, model: string, cached: bool,
     *               status: string, redactions: int, hash: string}
     * @throws \moodle_exception When AI is off, the person has not accepted the AI policy, the rate limit is reached or
     *                           every backend failed.
     */
    public static function run(request $request, array $options = []): array {
        if (!config::bool('aienabled')) {
            throw new \moodle_exception('erroraidisabled', 'local_aibridge');
        }
        $userid = \local_aibridge\local\actor::id();
        policy::require_accepted($userid);
        self::check_rate($userid);

        $scrubber = null;
        if (config::bool('scrubber')) {
            $scrubber = new scrubber(
                $options['scrubcontext'] ?? null,
                $options['people'] ?? [],
                !empty($options['verbatim'])
            );
            foreach ($request->messages as &$message) {
                $message['content'] = $scrubber->scrub((string)$message['content']);
            }
            unset($message);
        }
        $redactions = $scrubber ? $scrubber->redactions() : 0;
        $request->background = !empty($options['background']);
        $question = $scrubber ? $scrubber->scrub($request->question) : $request->question;
        modes::apply($request);

        $backend = config::str('backend');
        $model = self::model($request->tier);
        $prompt = $request->flatten();
        $hash = semantic_cache::hash($request->purpose, $request->mode, $backend . ':' . $model, $request->contextid, $prompt);
        $usecache = empty($options['nocache']) && semantic_cache::enabled_for($request->purpose);

        $response = null;
        $vector = null;
        $start = microtime(true);
        if ($usecache) {
            $hit = semantic_cache::get($hash);
            if ($hit === null) {
                $vector = self::embedding($backend, $question);
                $near = $vector ? semantic_cache::nearest(
                    $request->contextid,
                    $request->purpose,
                    $backend . ':' . $model,
                    $vector,
                    $prompt,
                    $question
                ) : null;
                $hit = $near['response'] ?? null;
            }
            if ($hit !== null) {
                $response = new response($hit, $backend, $model, 0, 0, (int)round((microtime(true) - $start) * 1000), true);
            }
        }

        $status = 'ok';
        if (!$response) {
            $response = self::complete_with_fallback($request, $backend, $model);
        }

        $raw = $response->text;
        $check = modes::check($request->mode, $raw, array_map(static fn($s) => $scrubber ? $scrubber->scrub((string)$s)
            : (string)$s, $options['secrets'] ?? []));
        if (!$check['ok']) {
            // Not kept, so that the next attempt gets a new answer.
            $status = 'rejected';
        } else if ($usecache && !$response->cached) {
            semantic_cache::put(
                $hash,
                $request->contextid,
                $request->purpose,
                $backend . ':' . $model,
                $prompt,
                $response->text,
                $vector
            );
        }
        $text = $scrubber ? $scrubber->rehydrate($check['text']) : $check['text'];

        $auditid = audit::record([
            'contextid' => $request->contextid, 'purpose' => $request->purpose, 'mode' => $request->mode,
            'provider' => $response->provider, 'model' => $response->model, 'prompthash' => $hash,
            'cached' => $response->cached, 'redactions' => $redactions,
            'latencyms' => $response->latencyms, 'tokensin' => $response->tokensin, 'tokensout' => $response->tokensout,
            'status' => $status,
        ]);
        \local_aibridge\event\ai_content_generated::fire($request->contextid ?: \context_system::instance()->id, $auditid, [
            'purpose' => $request->purpose, 'mode' => $request->mode, 'provider' => $response->provider,
            'cached' => $response->cached ? 1 : 0, 'status' => $status,
        ]);

        return ['text' => $text, 'raw' => $raw, 'auditid' => $auditid, 'provider' => $response->provider,
            'model' => $response->model, 'cached' => $response->cached, 'status' => $status,
            'redactions' => $redactions, 'hash' => $hash];
    }

    /**
     * Calls the main backend, then the fallback backend.
     *
     * @param request $request
     * @param string $backend
     * @param string $model
     * @return response
     * @throws \moodle_exception
     */
    private static function complete_with_fallback(request $request, string $backend, string $model): response {
        $fallback = config::str('fallbackbackend');
        foreach (array_unique(array_filter([$backend, $fallback])) as $name) {
            try {
                $client = self::client($name);
                $start = microtime(true);
                $response = $client->complete($request, $model);
                if (!$response->latencyms) {
                    $response->latencyms = (int)round((microtime(true) - $start) * 1000);
                }
                if (trim($response->text) === '') {
                    throw new \moodle_exception('errorempty', 'local_aibridge');
                }
                return $response;
            } catch (\Throwable $e) {
                debugging('local_aibridge backend ' . $name . ' failed: ' . http::sanitise($e->getMessage()), DEBUG_DEVELOPER);
            }
        }
        audit::record(['contextid' => $request->contextid, 'purpose' => $request->purpose, 'mode' => $request->mode,
            'provider' => $backend, 'model' => $model, 'prompthash' => '', 'status' => 'failed']);
        // Learners see this text, so it names no servers. The operations page shows administrators the backend's state.
        throw new \moodle_exception('errorbackend', 'local_aibridge');
    }

    /**
     * Embedding of a question for the semantic cache, or null when there is no question or the backend has none.
     *
     * @param string $backend
     * @param string $question
     * @return float[]|null
     */
    private static function embedding(string $backend, string $question): ?array {
        if (trim($question) === '') {
            return null;
        }
        try {
            $vectors = self::client($backend)->embed([semantic_cache::normalise($question)]);
            return $vectors[0] ?? null;
        } catch (\Throwable $e) {
            // A missing embedding only costs the semantic lookup, never the call.
            return null;
        }
    }
}
