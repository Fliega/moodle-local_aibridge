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

use local_aibridge\observer\event_observer;
use local_aibridge\storage\driver;
use local_aibridge\storage\factory;
use local_aibridge\storage\moodle_sql;
use local_aibridge\streaming\dispatcher;

/**
 * CoursePulse pipeline: capture, aggregation, delivery, retries, dead-letter queue, erasure.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\observer\event_observer
 * @covers     \local_aibridge\streaming\dispatcher
 * @covers     \local_aibridge\privacy\erasure
 */
final class pipeline_test extends \advanced_testcase {
    /**
     * Starts with an empty outbox: installing the test site already recorded events.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        // The capturing observer is external, so it only runs after a commit.
        $this->preventResetByRollback();
        event_observer::flush();
        $DB->delete_records('local_aibridge_outbox');
    }

    /**
     * Restores the storage driver.
     */
    protected function tearDown(): void {
        factory::set_for_testing(null);
        parent::tearDown();
    }

    /**
     * A course with a student who views it.
     *
     * @return array{0: \stdClass, 1: \stdClass}
     */
    private function course_with_view(): array {
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($user);
        \core\event\course_viewed::create(['context' => \context_course::instance($course->id)])->trigger();
        event_observer::flush();
        return [$course, $user];
    }

    /**
     * Events are buffered, stored at the end of the request, aggregated once and marked as sent.
     */
    public function test_capture_and_aggregate(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $user] = $this->course_with_view();
        $row = $DB->get_record('local_aibridge_outbox', ['eventname' => '\\core\\event\\course_viewed', 'userid' => $user->id]);
        $this->assertSame('pending', $row->status);
        $this->assertSame('highfreq', $row->priority);

        $stats = dispatcher::run();
        $this->assertGreaterThanOrEqual(1, $stats['aggregated']);
        $this->assertSame('local', $stats['mode']);
        $metric = $DB->get_record('local_aibridge_metrics', ['courseid' => $course->id, 'userid' => $user->id]);
        $this->assertSame(1, (int)$metric->events);
        $this->assertSame('sent', $DB->get_field('local_aibridge_outbox', 'status', ['id' => $row->id]));

        // A second run must not count the event again.
        dispatcher::run();
        $this->assertSame(1, (int)$DB->get_field('local_aibridge_metrics', 'events', ['id' => $metric->id]));
    }

    /**
     * Nothing is captured while CoursePulse is off.
     */
    public function test_disabled(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('pulseenabled', 0, 'local_aibridge');
        $this->course_with_view();
        $this->assertSame(0, $DB->count_records('local_aibridge_outbox'));
    }

    /**
     * Failed deliveries back off, then go to the dead-letter queue, from which they can be replayed.
     */
    public function test_retry_and_dlq(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('maxretries', 2, 'local_aibridge');
        $this->expectOutputRegex('/delivery failed/');
        $driver = new class implements driver {
            /** @var bool Whether writes fail. */
            public bool $fail = true;
            /** @var array Written events. */
            public array $written = [];
            #[\Override]
            public function name(): string {
                return 'test';
            }
            #[\Override]
            public function available(): array {
                return ['ok' => true, 'message' => ''];
            }
            #[\Override]
            public function write(array $events): void {
                if ($this->fail) {
                    throw new \moodle_exception('errorstorage', 'local_aibridge', '', 'down');
                }
                $this->written = array_merge($this->written, $events);
            }
            #[\Override]
            public function erase(string $pseudonym): int {
                return 0;
            }
            #[\Override]
            public function ensure_schema(): void {
            }
        };
        factory::set_for_testing($driver);
        $this->course_with_view();
        $now = time();
        $stats = dispatcher::run($now);
        $this->assertSame('direct', $stats['mode']);
        $this->assertGreaterThan(0, $stats['failed']);
        $row = $DB->get_record_select('local_aibridge_outbox', "status = 'retry'", null, '*', IGNORE_MULTIPLE);
        $this->assertSame(1, (int)$row->retries);
        $this->assertSame($now + 60, (int)$row->nextattempt);
        $this->assertSame(120, dispatcher::backoff(2));
        $this->assertSame(dispatcher::MAX_BACKOFF, dispatcher::backoff(20));

        $sink = $this->redirectEvents();
        dispatcher::run($now + 61);
        dispatcher::run($now + 400);
        $this->assertGreaterThan(0, $DB->count_records('local_aibridge_outbox', ['status' => 'dlq']));
        $events = array_filter($sink->get_events(), static fn($e) => $e instanceof event\events_deadlettered);
        $this->assertCount(1, $events);
        $sink->close();

        $driver->fail = false;
        $this->setAdminUser();
        $this->assertGreaterThan(0, dispatcher::replay());
        dispatcher::run($now + 500);
        $this->assertSame(0, $DB->count_records_select('local_aibridge_outbox', "status <> 'sent'"));
        $this->assertNotEmpty($driver->written);
        // Events without a person, such as creating the course, are written for "system".
        $actors = array_diff(array_column($driver->written, 'actor'), ['system']);
        $this->assertNotEmpty($actors);
        foreach ($actors as $actor) {
            $this->assertSame(32, strlen($actor), 'Stores receive pseudonyms, never user ids.');
        }
    }

    /**
     * Deleting a user erases their CoursePulse data and queues a tombstone.
     */
    public function test_user_deleted(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('streamused', 1, 'local_aibridge');
        [, $user] = $this->course_with_view();
        dispatcher::run();
        $this->setAdminUser();
        // The real observer runs here, so no event sink.
        delete_user($user);
        $this->assertSame(0, $DB->count_records('local_aibridge_metrics', ['userid' => $user->id]));
        $this->assertSame(0, $DB->count_records('local_aibridge_outbox', ['userid' => $user->id]));
        $tombstone = $DB->get_record('local_aibridge_outbox', ['priority' => 'tombstone']);
        $this->assertSame(local\pseudonym::of((int)$user->id), json_decode($tombstone->payload)->pseudonym);
        $this->assertSame('retry', $tombstone->status, 'Tombstones skip aggregation and go straight to delivery.');

        // The erasure itself is logged against the erased person.
        $sink = $this->redirectEvents();
        privacy\erasure::erase_user((int)$user->id);
        $erased = array_values(array_filter($sink->get_events(), static fn($e) => $e instanceof event\learner_data_erased));
        $this->assertCount(1, $erased);
        $this->assertSame((int)$user->id, (int)$erased[0]->relateduserid);
        $this->assertNotEmpty($erased[0]->get_description());
    }

    /**
     * A site without Kafka and external store has nobody to tell, so no erasure notices are kept.
     */
    public function test_no_erasure_notice_without_stream(): void {
        global $DB;
        $this->resetAfterTest();
        $this->course_with_view();
        dispatcher::run();
        $this->setAdminUser();
        delete_user($this->getDataGenerator()->create_user());
        $this->assertSame(0, $DB->count_records('local_aibridge_outbox', ['priority' => 'tombstone']));

        // Notices of earlier versions are cleared as before.
        $DB->insert_record('local_aibridge_outbox', (object)['eventname' => 'x', 'component' => 'local_aibridge',
            'priority' => 'tombstone', 'status' => 'retry', 'payload' => '{"pseudonym":"x"}']);
        dispatcher::run();
        $this->assertSame('sent', $DB->get_field('local_aibridge_outbox', 'status', ['priority' => 'tombstone']));

        // An address from the time before the first delivery was noted counts as used.
        set_config('clickhouseurl', 'https://clickhouse.example.org', 'local_aibridge');
        $this->assertTrue(privacy\erasure::queue_tombstone(5));
    }

    /**
     * An erasure notice queued while the stream is off waits, whatever runs meanwhile, and leaves when it is on again.
     */
    public function test_erasure_notice_waits_for_stream(): void {
        global $DB;
        $this->resetAfterTest();
        $this->expectOutputRegex('/CoursePulse is disabled/');
        $driver = new class extends moodle_sql {
            /** @var string[] Erased pseudonyms. */
            public array $erased = [];
            #[\Override]
            public function name(): string {
                return 'test';
            }
            #[\Override]
            public function erase(string $pseudonym): int {
                $this->erased[] = $pseudonym;
                return 1;
            }
        };
        factory::set_for_testing($driver);
        [, $user] = $this->course_with_view();
        [, $other] = $this->course_with_view();
        dispatcher::run();
        $expected = [local\pseudonym::of((int)$user->id), local\pseudonym::of((int)$other->id)];

        $this->setAdminUser();

        // First everything is off, then the figures of Moodle are on, but not the store.
        factory::set_for_testing(null);
        set_config('pulseenabled', 0, 'local_aibridge');
        delete_user($user);
        (new task\dispatch_outbox())->execute();
        set_config('pulseenabled', 1, 'local_aibridge');
        delete_user($other);
        dispatcher::run();
        dispatcher::run(time() + YEARSECS);
        $DB->set_field('local_aibridge_outbox', 'timecreated', time() - 3 * YEARSECS, ['priority' => 'tombstone']);
        (new task\cleanup())->execute();
        privacy\provider::delete_data_for_all_users_in_context(\context_system::instance());
        $this->assertSame(2, $DB->count_records('local_aibridge_outbox', ['priority' => 'tombstone', 'status' => 'retry']));

        factory::set_for_testing($driver);
        dispatcher::run();
        $this->assertSame($expected, $driver->erased);
        $this->assertSame(0, $DB->count_records('local_aibridge_outbox', ['priority' => 'tombstone', 'status' => 'retry']));
    }
}
