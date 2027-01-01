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

namespace local_aibridge;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response as HttpResponse;
use local_aibridge\client\http;
use local_aibridge\client\openai_compatible_client;
use local_aibridge\client\request;
use local_aibridge\client\router;

/**
 * What the plugin makes of the answers of a model server, also of broken ones. No request leaves the test.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\client\http
 * @covers     \local_aibridge\client\openai_compatible_client
 * @covers     \local_aibridge\client\url_guard
 * @covers     \local_aibridge\client\router
 */
final class client_test extends \advanced_testcase {
    /** @var string Key of the model server. */
    private const KEY = 'sk-4711-abcdefgh';

    /** @var array Requests the server has received, with their options. */
    private array $sent = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->sent = [];
        foreach (
            ['backend' => 'openai', 'endpoint' => 'http://models.example.com:8000/v1/', 'apikey' => self::KEY,
                'fastmodel' => 'small', 'allowedhosts' => 'models.example.com:8000', 'timeout' => 45] as $name => $value
        ) {
            set_config($name, $value, 'local_aibridge');
        }
        \core_ai\manager::user_policy_accepted((int)get_admin()->id, \context_system::instance()->id);
    }

    protected function tearDown(): void {
        http::set_handler_for_testing(null);
        parent::tearDown();
    }

    /**
     * Lets the server give these answers, one after the other.
     *
     * @param array $answers Texts, arrays for JSON, responses or exceptions.
     */
    private function answers(array $answers): void {
        $mock = new MockHandler(array_map(static fn($answer) => match (true) {
            is_array($answer) => new HttpResponse(200, [], json_encode($answer)),
            is_string($answer) => new HttpResponse(200, [], $answer),
            default => $answer,
        }, $answers));
        http::set_handler_for_testing(function ($request, array $options) use ($mock) {
            $this->sent[] = ['method' => $request->getMethod(), 'url' => (string)$request->getUri(),
                'key' => $request->getHeaderLine('Authorization'), 'body' => (string)$request->getBody(),
                'timeout' => $options['timeout']];
            return $mock($request, $options);
        });
    }

    /**
     * A completion as model servers send it.
     *
     * @param mixed $text
     * @param array $extra
     * @return array
     */
    private static function completion(mixed $text, array $extra = []): array {
        return $extra + ['model' => 'small:3b', 'choices' => [['message' => ['role' => 'assistant', 'content' => $text]]],
            'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 7]];
    }

    /**
     * Asks through the router and gives the text of the answer, or the error code.
     *
     * @param string $question
     * @return string
     */
    private function ask(string $question = 'Hello'): string {
        try {
            return router::run(new request('nudge', [['role' => 'user', 'content' => $question]]))['text'];
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * Address, key, time limit and text of a request, and the figures of the answer.
     */
    public function test_request_and_answer(): void {
        global $DB;
        $this->answers([self::completion('Is n<30 enough? 😀')]);
        $this->assertSame('Is n<30 enough? 😀', $this->ask('p<0.05 & "Größe" 王'));
        $this->assertCount(1, $this->sent);
        $sent = $this->sent[0];
        $this->assertSame(['POST', 'http://models.example.com:8000/v1/chat/completions', 'Bearer ' . self::KEY, 45], [
            $sent['method'], $sent['url'], $sent['key'], $sent['timeout']]);
        $body = json_decode($sent['body'], true);
        $this->assertSame(['small', false, 'p<0.05 & "Größe" 王'], [$body['model'], $body['stream'],
            end($body['messages'])['content']]);
        $audit = $DB->get_record('local_aibridge_audit', [], '*', MUST_EXIST);
        $this->assertEquals(['small:3b', 12, 7, 'ok'], [$audit->model, $audit->tokensin, $audit->tokensout, $audit->status]);
    }

    /**
     * Every unusable answer ends in the same message, which names neither the server nor its text.
     *
     * @param mixed $answer
     * @dataProvider unusable_answers
     */
    public function test_unusable_answers(mixed $answer): void {
        global $DB;
        $this->answers([$answer]);
        $this->assertSame('errorbackend', $this->ask());
        $this->assertDebuggingCalled();
        $this->assertCount(1, $this->sent);
        $this->assertSame('failed', $DB->get_field('local_aibridge_audit', 'status', []));
        $message = get_string('errorbackend', 'local_aibridge');
        $this->assertStringNotContainsString('models.example.com', $message);
    }

    /**
     * Answers of a server that is busy, broken, or something else than a model server.
     *
     * @return array
     */
    public static function unusable_answers(): array {
        $request = new HttpRequest('POST', 'http://models.example.com:8000/v1/chat/completions');
        return [
            'nothing' => [''],
            'half of a JSON text' => ['{"choices":[{"message":{"content":"Dear'],
            'page of a proxy' => ['<!DOCTYPE html><title>Welcome</title>'],
            'JSON of another program' => [['status' => 'fine']],
            'a number' => ['17'],
            'empty text' => [self::completion("  \n")],
            'no text' => [self::completion(null)],
            'a list in place of the text' => [self::completion([['type' => 'text', 'text' => 'Hello']])],
            'busy' => [new HttpResponse(503, ['Retry-After' => '30'], 'Service Unavailable')],
            'sent elsewhere' => [new HttpResponse(302, ['Location' => 'http://elsewhere.example.org/'], '')],
            'too long' => [str_repeat('a', 8388609)],
            'refused' => [new ConnectException('cURL error 7: Failed to connect to models.example.com port 8000', $request)],
            'hanging' => [new ConnectException('cURL error 28: Operation timed out after 45001 milliseconds', $request)],
        ];
    }

    /**
     * Unusual but readable answers are used.
     */
    public function test_answers_with_unexpected_parts(): void {
        $this->answers([self::completion('One', ['model' => ['small'], 'usage' => 'none'])]);
        $result = router::run(new request('nudge', [['role' => 'user', 'content' => 'Hello']]));
        $this->assertSame(['One', 'small'], [$result['text'], $result['model']]);
        $long = str_repeat('A long answer about n<30. ', 40000);
        $this->answers([self::completion($long)]);
        $this->assertSame($long, $this->ask());
    }

    /**
     * Broken characters in a source text do not cost the request.
     */
    public function test_broken_characters(): void {
        $this->answers([self::completion('Summary')]);
        $response = (new openai_compatible_client())->complete(
            new request('summary', [['role' => 'user', 'content' => "Mean \xE4 and median"]]),
            'small'
        );
        $this->assertSame('Summary', $response->text);
        $this->assertStringContainsString('and median', json_decode($this->sent[0]['body'], true)['messages'][0]['content']);
    }

    /**
     * The state of the server on the operations page.
     *
     * @param mixed $answer
     * @param bool $ok
     * @param string $message
     * @dataProvider health_answers
     */
    public function test_health(mixed $answer, bool $ok, string $message): void {
        $this->answers([$answer]);
        $this->assertSame(['ok' => $ok, 'message' => $message], (new openai_compatible_client())->health());
        $this->assertSame('http://models.example.com:8000/v1/models', $this->sent[0]['url']);
    }

    /**
     * Answers to the question for the models.
     *
     * @return array
     */
    public static function health_answers(): array {
        return [
            'two models' => [['data' => [['id' => 'small:3b'], ['id' => 'large']]], true, 'Reachable. Models: small:3b, large'],
            'no model yet' => [['object' => 'list', 'data' => null], true, 'Reachable. Models: -'],
            'page of a proxy' => ['<!DOCTYPE html><title>Welcome</title>', false, 'Request failed: invalid JSON'],
            'JSON of another program' => [['data' => 'ready'], false, 'Request failed: invalid JSON'],
            'strange names' => [['data' => [['id' => ['x']], ['id' => 'small']]], true, 'Reachable. Models: small'],
            'busy' => [new HttpResponse(503, [], 'Service Unavailable'), false, 'HTTP 503'],
        ];
    }

    /**
     * Messages of servers and of the network keep no key and no password, however the server writes them.
     *
     * @param string $message
     * @param string $secret
     * @param string $kept
     * @dataProvider messages_with_secrets
     */
    public function test_messages_without_secrets(string $message, string $secret, string $kept): void {
        set_config('clickhousepassword', 'Gr√ün&heim', 'local_aibridge');
        $clean = http::sanitise($message);
        $this->assertStringNotContainsString($secret, $clean);
        $this->assertStringContainsString($kept, $clean);
    }

    /**
     * Messages with a secret in them.
     *
     * @return array
     */
    public static function messages_with_secrets(): array {
        return [
            'header' => ['Header Authorization: Bearer abc.def refused', 'abc.def', 'refused'],
            'JSON' => ['{"error":"no access","api_key":"topsecret","code":401}', 'topsecret', '"code":401'],
            'JSON with spaces' => ['{"password": "topsecret", "code": 401}', 'topsecret', '"code": 401'],
            'sentence' => ['Incorrect API key provided: ' . self::KEY . '. Look at your account.', self::KEY, 'your account'],
            'password of the store' => ['Access denied for reader with Gr√ün&heim', 'Gr√ün&heim', 'Access denied'],
            'address' => ['Failed: mongodb://reader:topsecret@db.example.com/pulse', 'topsecret', 'db.example.com'],
        ];
    }

    /**
     * The body of an error is cleaned before it is shortened, so no half key is left at its end.
     */
    public function test_key_at_the_end_of_a_shortened_message(): void {
        $this->answers([new HttpResponse(401, [], str_repeat('x', 189) . ' ' . self::KEY)]);
        try {
            http::post_json('http://models.example.com:8000/v1/embeddings', []);
            $this->fail('A refused request gave an answer.');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
            $this->assertStringNotContainsString('sk-4711', $e->getMessage());
        }
    }

    /**
     * Addresses that are never called, whatever the list of allowed hosts says.
     *
     * @param string $url
     * @param string $errorcode
     * @dataProvider refused_addresses
     */
    public function test_refused_addresses(string $url, string $errorcode): void {
        set_config('allowedhosts', "169.254.169.254\n127.0.0.1:11434", 'local_aibridge');
        set_config('curlsecurityblockedhosts', "127.0.0.1\n10.0.0.0/8");
        $this->answers([['data' => []]]);
        try {
            http::send('GET', $url);
            $this->fail('The address was called.');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
        $this->assertSame([], $this->sent);
    }

    /**
     * Addresses and the reason for the refusal.
     *
     * @return array
     */
    public static function refused_addresses(): array {
        return [
            'metadata of a cloud' => ['http://169.254.169.254/latest/meta-data/', 'errorurlblocked'],
            'another port of an allowed host' => ['http://127.0.0.1:6379/', 'errorurlblocked'],
            'private network' => ['http://10.1.2.3/v1/models', 'errorurlblocked'],
            'password in the address' => ['http://me:secret@models.example.com/', 'errorurl'],
            'file' => ['file:///etc/passwd', 'errorurl'],
        ];
    }

    /**
     * An allowed private host is called.
     */
    public function test_allowed_private_host(): void {
        set_config('allowedhosts', '127.0.0.1:11434', 'local_aibridge');
        set_config('curlsecurityblockedhosts', '127.0.0.1');
        $this->answers([['data' => []]]);
        $this->assertSame(200, http::send('GET', 'http://127.0.0.1:11434/v1/models')['status']);
    }
}
