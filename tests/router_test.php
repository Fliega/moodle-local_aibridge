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

use local_aibridge\client\client_interface;
use local_aibridge\client\request;
use local_aibridge\client\response;
use local_aibridge\client\router;

/**
 * The AI router: scrubbing, cache, fallback, audit and events.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\client\router
 * @covers     \local_aibridge\privacy\name_finder
 * @covers     \local_aibridge\context\solutions
 * @covers     \local_aibridge\privacy\scrubber
 * @covers     \local_aibridge\cache\semantic_cache
 * @covers     \local_aibridge\local\policy
 * @covers     \local_aibridge\local\jobs
 * @covers     \local_aibridge\client\core_ai_client
 * @covers     \local_aibridge\external\generate_content
 */
final class router_test extends \advanced_testcase {
    /**
     * Restores the real clients.
     */
    protected function tearDown(): void {
        router::set_client_for_testing('mock', null);
        router::set_client_for_testing('openai', null);
        router::set_client_for_testing('core_ai', null);
        parent::tearDown();
    }

    /**
     * A client that records prompts and echoes them.
     *
     * @return client_interface
     */
    private function echo_client(): client_interface {
        return new class implements client_interface {
            /** @var string[] Prompts seen. */
            public array $prompts = [];
            /** @var string Start of the reply. */
            public string $prefix = 'Reply to ';
            #[\Override]
            public function name(): string {
                return 'echo';
            }
            #[\Override]
            public function complete(request $request, string $model): response {
                $this->prompts[] = $request->flatten();
                return new response($this->prefix . end($request->messages)['content'], 'echo', $model, 10, 5, 3);
            }
            #[\Override]
            public function embed(array $texts): ?array {
                return null;
            }
            #[\Override]
            public function health(): array {
                return ['ok' => true, 'message' => ''];
            }
        };
    }

    /**
     * Accepts the AI usage policy for a person.
     *
     * @param int $userid
     */
    private function accept_policy(int $userid): void {
        \core_ai\manager::user_policy_accepted($userid, \context_system::instance()->id);
    }

    /**
     * Error code of a call, or an empty string when it works.
     *
     * @param callable $call
     * @return string
     */
    private function error_code(callable $call): string {
        try {
            $call();
            return '';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * Without an accepted AI policy nothing is sent, neither to a configured endpoint nor to the Moodle AI provider.
     */
    public function test_policy_on_every_backend(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $page = $gen->create_module('page', ['course' => $course->id]);
        $contextid = \context_course::instance($course->id)->id;
        set_config('tutorenabled', 1, 'local_aibridge');
        set_config('ratelimit', 2, 'local_aibridge');
        foreach (['openai', 'core_ai'] as $backend) {
            set_config('backend', $backend, 'local_aibridge');
            $client = $this->echo_client();
            router::set_client_for_testing($backend, $client);
            $student = $gen->create_and_enrol($course, 'student');
            $teacher = $gen->create_and_enrol($course, 'editingteacher');
            $tutor = static fn() => external\ask_tutor::execute((int)$page->cmid, 'Why is that?');
            $query = static fn() => external\nl_query::execute($contextid, 'How active was the course?');
            $draft = static fn() => external\generate_content::execute((int)$course->id, 'summary', 0, 'Some text');

            $this->setUser($student);
            // Refused requests do not use up the hourly limit.
            $this->assertSame(['errorpolicy', 'errorpolicy', 'errorpolicy'], array_map(
                fn($call) => $this->error_code($call),
                [$tutor, $tutor, $tutor]
            ), $backend);
            $this->setUser($teacher);
            $this->assertSame('errorpolicy', $this->error_code($query), $backend);
            $this->assertSame('errorpolicy', $this->error_code($draft), $backend);
            $this->assertSame([], $client->prompts, $backend);
            $this->assertSame(0, $DB->count_records('local_aibridge_jobs', ['userid' => $teacher->id]));

            // The acceptance of one person does not count for another.
            $this->accept_policy((int)$student->id);
            $this->assertSame('errorpolicy', $this->error_code($query), $backend);
            $this->setUser($student);
            $this->assertSame('', $this->error_code($tutor), $backend);
            $this->accept_policy((int)$teacher->id);
            $this->setUser($teacher);
            $this->assertSame('', $this->error_code($query), $backend);
            $this->assertSame('', $this->error_code($draft), $backend);
            $this->assertCount(2, $client->prompts, $backend);
        }
    }

    /**
     * A draft that waits in the background is not sent when the acceptance is missing at that moment.
     */
    public function test_policy_when_job_runs(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $client = $this->echo_client();
        router::set_client_for_testing('mock', $client);
        router::set_client_for_testing('openai', $client);
        $jobid = external\generate_content::execute((int)$course->id, 'summary', 0, 'Some text')['jobid'];
        // The site moves from the mock to a real model while the job waits.
        set_config('backend', 'openai', 'local_aibridge');
        $this->expectOutputRegex('/AI usage policy/');
        local\jobs::run($jobid);
        $this->assertSame('failed', $DB->get_field('local_aibridge_jobs', 'status', ['id' => $jobid]));
        $this->assertSame([], $client->prompts);
    }

    /**
     * The mock needs no acceptance, unless a real backend stands in for it.
     */
    public function test_policy_with_mock(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $run = static fn() => router::run(new request('nudge', [['role' => 'user', 'content' => 'Hello']]));
        $this->assertSame('', $this->error_code($run));
        set_config('fallbackbackend', 'openai', 'local_aibridge');
        $this->assertSame('errorpolicy', $this->error_code($run));
        $this->accept_policy((int)get_admin()->id);
        $this->assertSame('', $this->error_code($run));
    }

    /**
     * Names never reach the model, but come back in the answer; the call is audited and logged.
     */
    public function test_scrub_and_audit(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol(
            $course,
            'student',
            ['firstname' => 'Lena', 'lastname' => 'Müller']
        );
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $client = $this->echo_client();
        router::set_client_for_testing('mock', $client);
        $context = \context_course::instance($course->id);
        $sink = $this->redirectEvents();
        $result = router::run(new request(
            'nudge',
            [['role' => 'user', 'content' => 'Write to Lena Müller at ' . $student->email]],
            request::TIER_FAST,
            false,
            200,
            0.2,
            $context->id
        ), ['scrubcontext' => $context]);
        $this->assertStringNotContainsString('Müller', $client->prompts[0]);
        $this->assertStringNotContainsString($student->email, $client->prompts[0]);
        $this->assertStringContainsString('Lena Müller', $result['text']);
        $this->assertGreaterThanOrEqual(2, $result['redactions']);
        $audit = $DB->get_record('local_aibridge_audit', ['id' => $result['auditid']]);
        $this->assertSame((int)$teacher->id, (int)$audit->userid);
        $this->assertSame('ok', $audit->status);
        $events = array_values(array_filter($sink->get_events(), static fn($e) => $e instanceof event\ai_content_generated));
        $this->assertCount(1, $events);
        $this->assertSame('nudge', $events[0]->other['purpose']);
    }

    /**
     * The same question twice is answered from the cache the second time.
     */
    public function test_cache(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $client = $this->echo_client();
        router::set_client_for_testing('mock', $client);
        $make = static fn() => new request('summary', [['role' => 'user', 'content' => 'Summarise   photosynthesis']]);
        $first = router::run($make());
        $second = router::run(new request('summary', [['role' => 'user', 'content' => 'summarise photosynthesis']]));
        $this->assertFalse($first['cached']);
        $this->assertTrue($second['cached']);
        $this->assertCount(1, $client->prompts);
        $this->assertSame($first['text'], $second['text']);
    }

    /**
     * A failing backend falls back to the second one.
     */
    public function test_fallback(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->accept_policy((int)get_admin()->id);
        set_config('backend', 'openai', 'local_aibridge');
        set_config('fallbackbackend', 'mock', 'local_aibridge');
        router::set_client_for_testing('openai', new class implements client_interface {
            #[\Override]
            public function name(): string {
                return 'openai';
            }
            #[\Override]
            public function complete(request $request, string $model): response {
                throw new \moodle_exception('errorhttp', 'local_aibridge', '', 'connection refused');
            }
            #[\Override]
            public function embed(array $texts): ?array {
                return null;
            }
            #[\Override]
            public function health(): array {
                return ['ok' => false, 'message' => ''];
            }
        });
        $result = router::run(new request('nudge', [['role' => 'user', 'content' => "COURSE: Statistik\nHello"]]));
        $this->assertSame('mock', $result['provider']);
        $this->assertDebuggingCalled('local_aibridge backend openai failed: Request failed: connection refused', DEBUG_DEVELOPER);
    }

    /**
     * When every backend fails, the message for the user does not describe the server.
     */
    public function test_failure_message(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        router::set_client_for_testing('mock', new class implements client_interface {
            #[\Override]
            public function name(): string {
                return 'mock';
            }
            #[\Override]
            public function complete(request $request, string $model): response {
                throw new \moodle_exception('errorhttp', 'local_aibridge', '', 'no route to llm.internal.example:11434');
            }
            #[\Override]
            public function embed(array $texts): ?array {
                return null;
            }
            #[\Override]
            public function health(): array {
                return ['ok' => false, 'message' => ''];
            }
        });
        try {
            router::run(new request('nudge', [['role' => 'user', 'content' => 'Hello']]));
            $this->fail('The call must fail.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorbackend', $e->errorcode);
            $this->assertStringNotContainsString('llm.internal.example', $e->getMessage());
        }
        $this->assertDebuggingCalled();
        $this->assertSame(1, $DB->count_records('local_aibridge_audit', ['status' => 'failed']));
    }

    /**
     * Answers to learners repeat a name as it was typed, answers to teachers carry the full name.
     */
    public function test_names_as_typed(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $gen->create_and_enrol($course, 'student', ['firstname' => 'Lena', 'lastname' => 'Müller']);
        $page = $gen->create_module('page', ['course' => $course->id]);
        $this->setUser($gen->create_and_enrol($course, 'student', ['firstname' => 'Jonas', 'lastname' => 'Keller']));
        set_config('tutorenabled', 1, 'local_aibridge');
        $client = $this->echo_client();
        router::set_client_for_testing('mock', $client);

        $answer = external\ask_tutor::execute((int)$page->cmid, 'Is Müller right about this?')['answer'];
        $this->assertStringNotContainsString('Müller', $client->prompts[0]);
        $this->assertStringContainsString('Müller', $answer);
        $this->assertStringNotContainsString('Lena', $answer);

        $context = \context_course::instance($course->id);
        $result = router::run(new request(
            'nudge',
            [['role' => 'user', 'content' => 'Write to Müller']],
            request::TIER_FAST,
            false,
            200,
            0.2,
            $context->id
        ), ['scrubcontext' => $context]);
        $this->assertStringContainsString('Lena Müller', $result['text']);
    }

    /**
     * The hourly limit stops a user.
     */
    public function test_rate_limit(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ratelimit', 2, 'local_aibridge');
        router::run(new request('nudge', [['role' => 'user', 'content' => 'a']]));
        router::run(new request('nudge', [['role' => 'user', 'content' => 'b']]));
        $this->expectException(\moodle_exception::class);
        router::run(new request('nudge', [['role' => 'user', 'content' => 'c']]));
    }

    /**
     * A Socratic tutor that gives the answer away is replaced by the fallback text.
     */
    public function test_guardrail(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        router::set_client_for_testing('mock', $this->echo_client());
        $result = router::run(new request(
            'tutor',
            [['role' => 'user', 'content' => 'Is it mitochondria?']],
            request::TIER_FAST,
            false,
            100,
            0.2,
            0,
            guardrails\modes::SOCRATIC
        ), ['secrets' => ['mitochondria']]);
        $this->assertSame('rejected', $result['status']);
        $this->assertSame(get_string('guardrailfallback', 'local_aibridge'), $result['text']);
    }

    /**
     * Names in analytics questions do not reach the model, neither in a course nor in a category.
     */
    public function test_plain_language_query_hides_names(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $course = $gen->create_course(['category' => $category->id]);
        $gen->create_and_enrol($course, 'student', ['firstname' => 'Lena', 'lastname' => 'Müller']);
        $gen->create_user(['firstname' => 'Robin', 'lastname' => 'Day']);
        $client = $this->echo_client();
        router::set_client_for_testing('mock', $client);

        $this->setUser($gen->create_and_enrol($course, 'editingteacher'));
        external\nl_query::execute(\context_course::instance($course->id)->id, 'How active was Lena Müller per day?');
        $this->assertStringNotContainsString('Müller', $client->prompts[0]);
        $this->assertStringNotContainsString('Lena', $client->prompts[0]);
        $this->assertStringContainsString('How active was [STUDENT_1] per day?', $client->prompts[0]);

        $this->setAdminUser();
        $categoryid = \context_coursecat::instance($category->id)->id;
        external\nl_query::execute($categoryid, 'How active was Müller per day?');
        $this->assertStringNotContainsString('Müller', $client->prompts[1]);
        $this->assertStringContainsString('per day?', $client->prompts[1]);
        external\nl_query::execute($categoryid, 'lena müller: how many events?');
        $this->assertStringNotContainsStringIgnoringCase('müller', $client->prompts[2]);
        $this->assertStringNotContainsStringIgnoringCase('lena', $client->prompts[2]);
    }

    /**
     * A tutor reply that contains the right answer of a lesson question is not shown.
     */
    public function test_tutor_hides_lesson_answers(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $lesson = $gen->create_module('lesson', ['course' => $course->id, 'name' => 'Parts of the cell']);
        $page = $gen->get_plugin_generator('mod_lesson')->create_question_multichoice($lesson, [
            'answer_editor' => [
                ['text' => '<p>Mitochondria</p>', 'format' => FORMAT_HTML],
                ['text' => '<p>Ribosomes</p>', 'format' => FORMAT_HTML],
            ],
            'jumpto' => [LESSON_NEXTPAGE, LESSON_THISPAGE],
            'score' => [1, 0],
        ]);
        $cm = get_fast_modinfo($course)->get_cm($lesson->cmid);
        $this->assertSame(['Mitochondria'], context\solutions::from_cm($cm, (int)$student->id));
        $other = $gen->create_module('page', ['course' => $course->id]);
        $this->assertSame([], context\solutions::from_cm(get_fast_modinfo($course)->get_cm($other->cmid), (int)$student->id));

        $this->setUser($student);
        set_config('tutorenabled', 1, 'local_aibridge');
        router::set_client_for_testing('mock', $this->echo_client());
        $leak = external\ask_tutor::execute((int)$lesson->cmid, 'Is it the mitochondria?');
        $this->assertSame('rejected', $leak['status']);
        $this->assertStringNotContainsStringIgnoringCase('mitochondria', $leak['answer']);
        $harmless = external\ask_tutor::execute((int)$lesson->cmid, 'Is it the ribosomes?');
        $this->assertSame('ok', $harmless['status']);

        // Words of the title are no secret, and neither is an answer the learner has found.
        $DB->set_field('lesson_answers', 'answer', 'Cell', ['pageid' => $page->id, 'jumpto' => LESSON_NEXTPAGE]);
        $this->assertSame([], context\solutions::from_cm($cm, (int)$student->id));
        $DB->set_field('lesson_answers', 'answer', 'Mitochondria', ['pageid' => $page->id, 'jumpto' => LESSON_NEXTPAGE]);
        $DB->insert_record('lesson_attempts', (object)['lessonid' => $lesson->id, 'pageid' => $page->id,
            'userid' => $student->id, 'answerid' => 0, 'retry' => 0, 'correct' => 1, 'useranswer' => '', 'timeseen' => time()]);
        $this->assertSame([], context\solutions::from_cm($cm, (int)$student->id));
    }

    /**
     * An answer counts as given away only as a whole word.
     */
    public function test_answer_check_uses_whole_words(): void {
        $check = static fn(string $text) => guardrails\modes::check(guardrails\modes::SOCRATIC, $text, ['cell'])['ok'];
        $this->assertTrue($check('What does cellular mean?'));
        $this->assertFalse($check('Could it be a cell?'));
    }

    /**
     * An answer is used again for a question with the same meaning, but only on the same page and with the same numbers.
     */
    public function test_similar_questions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $client = new class implements client_interface {
            /** @var string[] Questions seen. */
            public array $asked = [];
            /** @var string[] Texts that were embedded. */
            public array $embedded = [];
            #[\Override]
            public function name(): string {
                return 'mock';
            }
            #[\Override]
            public function complete(request $request, string $model): response {
                $this->asked[] = $request->question;
                return new response('What does "' . $request->question . '" tell you?', 'mock', $model, 1, 1, 1);
            }
            #[\Override]
            public function embed(array $texts): ?array {
                array_push($this->embedded, ...$texts);
                return array_map(static fn($text) => str_contains($text, 'median') ? [1.0, 0.0] : [0.0, 1.0], $texts);
            }
            #[\Override]
            public function health(): array {
                return ['ok' => true, 'message' => ''];
            }
        };
        router::set_client_for_testing('mock', $client);
        $page = 'The median is the value in the middle.';
        $ask = static fn(string $question, string $page, string $mode = 'socratic_tutor') => router::run(
            local\prompts::tutor($question, [$page], $mode, (int)SYSCONTEXTID)
        )['cached'];

        $this->assertFalse($ask('How do I compute the median?', $page));
        $this->assertTrue($ask('How can I calculate the median?', $page));
        // Only the question is compared. The text of the page would make all questions about it look the same.
        $this->assertSame(['how do i compute the median?', 'how can i calculate the median?'], $client->embedded);
        $this->assertFalse($ask('What is a small sample?', $page));
        $this->assertFalse($ask('How can I calculate the median?', 'Another page.'));
        $this->assertFalse($ask('Is the median of 7 values the 4th?', $page));
        $this->assertFalse($ask('Is the median of 9 values the 4th?', $page));
        $this->assertFalse($ask('Is the median p<0.05?', $page));
        $this->assertFalse($ask('Is the median p>0.05?', $page));

        // Questions about figures differ in single words, so only the same question gets the same answer.
        $count = count($client->embedded);
        router::run(local\prompts::nl_query('Median of events last week', (int)SYSCONTEXTID));
        $this->assertFalse(router::run(local\prompts::nl_query('Median of events last month', (int)SYSCONTEXTID))['cached']);
        $this->assertCount($count, $client->embedded);
    }

    /**
     * An answer that is of no use is not kept, so that the next attempt can work.
     */
    public function test_unusable_answers_are_not_kept(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $page = $gen->create_module('page', ['course' => $course->id, 'content' => 'Text']);
        $this->setUser($gen->create_and_enrol($course, 'editingteacher'));
        set_config('tutorenabled', 1, 'local_aibridge');
        $client = $this->echo_client();
        router::set_client_for_testing('mock', $client);
        $contextid = (int)\context_course::instance($course->id)->id;

        // No question mark, no questions, no query: all three are refused.
        $this->assertSame('rejected', external\ask_tutor::execute((int)$page->cmid, 'Tell me')['status']);
        $jobid = external\generate_content::execute((int)$course->id, 'rubric', 0, 'Text', 'Is n<30 enough?')['jobid'];
        local\jobs::run($jobid);
        $this->assertStringContainsString('TOPIC: Is n<30 enough?', $client->prompts[1]);
        $client->prefix = '{"metric":"weather"} ';
        $this->assertNotEmpty(external\nl_query::execute($contextid, 'How is the weather?')['errors']);
        $this->assertSame(0, $DB->count_records('local_aibridge_cache'));
        $this->assertSame('required', $this->error_code(fn() => external\ask_tutor::execute((int)$page->cmid, ' ')));
    }

    /**
     * A draft whose process was ended in the middle fails with a message and does not block further drafts.
     */
    public function test_interrupted_job(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->setUser($gen->create_and_enrol($course, 'editingteacher'));
        $jobid = external\generate_content::execute((int)$course->id, 'summary', 0, 'Text')['jobid'];
        $DB->set_field('local_aibridge_jobs', 'status', 'running', ['id' => $jobid]);
        local\jobs::run($jobid);
        $job = external\get_job::execute($jobid);
        $this->assertSame('failed', $job['status']);
        $this->assertSame(get_string('errorinterrupted', 'local_aibridge'), $job['error']);
    }

    /**
     * Requests through the AI subsystem of Moodle end after the time of the setting.
     */
    public function test_time_limit_of_core_ai(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('timeout', 40, 'local_aibridge');
        $timeout = null;
        $manager = $this->createStub(\core_ai\manager::class);
        $manager->method('process_action')->willReturnCallback(function () use (&$timeout) {
            $timeout = \core\di::get(\core\http_client::class)->getConfig('timeout');
            throw new \RuntimeException('Connection refused');
        });
        \core\di::set(\core_ai\manager::class, $manager);
        $before = \core\di::get(\core\http_client::class);
        try {
            (new client\core_ai_client())->complete(new request('summary', [['role' => 'user', 'content' => 'Text']]), '');
            $this->fail('The request must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame(40, $timeout);
        }
        // Drafts in the background may take longer than the answers of the tutor.
        $request = new request('summary', [['role' => 'user', 'content' => 'Text']]);
        $request->background = true;
        $this->assertSame(300, $request->timeout());
        set_config('timeout', 900, 'local_aibridge');
        $this->assertSame(900, $request->timeout());
        $this->assertSame($before, \core\di::get(\core\http_client::class));
    }

    /**
     * Two requests of one person at the same moment count both.
     */
    public function test_rate_limit_of_simultaneous_requests(): void {
        global $CFG;
        require_once(__DIR__ . '/fixtures/busy_lock_factory.php');
        $this->resetAfterTest();
        set_config('ratelimit', 1, 'local_aibridge');
        $CFG->lock_factory = busy_lock_factory::class;
        $userid = (int)$this->getDataGenerator()->create_user()->id;
        busy_lock_factory::$other = fn() => router::check_rate($userid);
        $this->assertSame('errorratelimit', $this->error_code(fn() => router::check_rate($userid)));
        // Somebody else still has all of their requests.
        $this->assertSame('', $this->error_code(fn() => router::check_rate($userid + 1)));
    }

    /**
     * No limit with 0, and none with a negative number that was typed by mistake.
     */
    public function test_no_rate_limit(): void {
        $this->resetAfterTest();
        foreach ([0, -5] as $limit) {
            set_config('ratelimit', $limit, 'local_aibridge');
            for ($i = 0; $i < 40; $i++) {
                router::check_rate(7);
            }
            $this->assertFalse(\cache::make('local_aibridge', 'ratelimit')->get('7_' . intdiv(time(), HOURSECS)));
        }
    }
}
