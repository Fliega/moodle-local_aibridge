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

use local_aibridge\analytics\nl_query_builder;
use local_aibridge\external\draft_nudge;
use local_aibridge\external\generate_content;
use local_aibridge\external\nl_query;
use local_aibridge\external\query_analytics;
use local_aibridge\external\send_nudge;
use local_aibridge\local\jobs;

/**
 * Who sees which learners, quizzes, questions and pages.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\analytics\group_access
 * @covers     \local_aibridge\analytics\dashboard
 * @covers     \local_aibridge\external\query_analytics
 * @covers     \local_aibridge\external\send_nudge
 * @covers     \local_aibridge\external\draft_nudge
 * @covers     \local_aibridge\external\generate_content
 * @covers     \local_aibridge\external\nl_query
 * @covers     \local_aibridge\local\jobs
 */
final class access_test extends \advanced_testcase {
    /**
     * A course with separate groups A and B, three learners and one alert in each, and a tutor in group A.
     *
     * @return \stdClass course, context, lead (editing teacher), tutor, groups, alerts and learners, the last three by name.
     */
    private function separate_groups(): \stdClass {
        $this->resetAfterTest();
        set_config('mink', 2, 'local_aibridge');
        $gen = $this->getDataGenerator();
        /** @var \local_aibridge_generator $plugin */
        $plugin = $gen->get_plugin_generator('local_aibridge');
        $course = $gen->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1, 'enablecompletion' => 1]);
        $setup = (object)['course' => $course, 'context' => \context_course::instance($course->id),
            'lead' => $gen->create_and_enrol($course, 'editingteacher'), 'tutor' => $gen->create_and_enrol($course, 'teacher'),
            'groups' => [], 'alerts' => [], 'learners' => []];
        foreach (['A', 'B'] as $name) {
            $setup->groups[$name] = $gen->create_group(['courseid' => $course->id, 'name' => $name]);
            for ($i = 0; $i < 3; $i++) {
                $learner = $gen->create_and_enrol($course, 'student');
                $gen->create_group_member(['groupid' => $setup->groups[$name]->id, 'userid' => $learner->id]);
                $plugin->create_metric(['courseid' => $course->id, 'userid' => $learner->id, 'events' => 4, 'writes' => 1]);
            }
            $setup->learners[$name] = $learner;
            $setup->alerts[$name] = $plugin->create_alert(['courseid' => $course->id, 'userid' => $learner->id]);
        }
        $gen->create_group_member(['groupid' => $setup->groups['A']->id, 'userid' => $setup->tutor->id]);
        return $setup;
    }

    /**
     * Data of a widget as the current user gets it.
     *
     * @param \stdClass $course
     * @param string $widget
     * @param int $groupid
     * @return array
     */
    private function widget(\stdClass $course, string $widget, int $groupid = 0): array {
        return json_decode(query_analytics::execute((int)$course->id, $widget, 28, '', $groupid)['data'], true);
    }

    /**
     * The dashboard of a tutor covers the learners of their own groups, also after somebody else filled the cache.
     */
    public function test_dashboard_respects_groups(): void {
        $setup = $this->separate_groups();
        $this->setUser($setup->lead);
        $this->assertCount(2, $this->widget($setup->course, 'alerts')['items']);
        $summary = $this->widget($setup->course, 'summary');
        $this->assertSame([6, 6, 24, 2], [$summary['learners'], $summary['active'], $summary['events'], $summary['openalerts']]);

        $this->setUser($setup->tutor);
        $alerts = $this->widget($setup->course, 'alerts')['items'];
        $this->assertSame([(int)$setup->alerts['A']->id], array_column($alerts, 'id'));
        $summary = $this->widget($setup->course, 'summary');
        $this->assertSame([3, 3, 12, 1], [$summary['learners'], $summary['active'], $summary['events'], $summary['openalerts']]);
        $heatmap = $this->widget($setup->course, 'heatmap');
        $this->assertSame(12, array_sum(array_map(
            static fn($day) => array_sum(array_column($day, 'events')),
            $heatmap['cells']
        )));

        $this->expectException(\required_capability_exception::class);
        $this->widget($setup->course, 'summary', (int)$setup->groups['B']->id);
    }

    /**
     * A tutor who is in no group sees nobody.
     */
    public function test_tutor_without_group(): void {
        $setup = $this->separate_groups();
        groups_remove_member($setup->groups['A']->id, $setup->tutor->id);
        $this->setUser($setup->tutor);
        $this->assertSame([], $this->widget($setup->course, 'alerts')['items']);
        $summary = $this->widget($setup->course, 'summary');
        $this->assertSame([0, 0, 0, 0], [$summary['learners'], $summary['active'], $summary['events'], $summary['openalerts']]);
    }

    /**
     * Event counts of very few learners are hidden like the number of learners.
     */
    public function test_small_groups_are_hidden(): void {
        $setup = $this->separate_groups();
        set_config('mink', 4, 'local_aibridge');
        $this->setUser($setup->tutor);
        $summary = $this->widget($setup->course, 'summary');
        $this->assertNull($summary['active']);
        $this->assertNull($summary['events']);
        $this->assertNull($summary['writes']);
    }

    /**
     * Ways to act on an alert.
     *
     * @return array
     */
    public static function alert_action_provider(): array {
        return ['draft' => ['draft'], 'send' => ['send'], 'dismiss' => ['dismiss']];
    }

    /**
     * Runs an action on an alert.
     *
     * @param string $action
     * @param int $alertid
     * @return array
     */
    private function act(string $action, int $alertid): array {
        return $action === 'draft' ? draft_nudge::execute($alertid) : send_nudge::execute($alertid, $action, 'Hello');
    }

    /**
     * Alerts of another group cannot be drafted, sent or dismissed.
     *
     * @dataProvider alert_action_provider
     * @param string $action
     */
    public function test_alert_of_other_group(string $action): void {
        global $DB;
        $setup = $this->separate_groups();
        $this->setUser($setup->tutor);
        $sink = $this->redirectMessages();
        try {
            $this->act($action, (int)$setup->alerts['B']->id);
            $this->fail('The alert belongs to another group.');
        } catch (\required_capability_exception $e) {
            $this->assertSame('open', $DB->get_field('local_aibridge_alerts', 'status', ['id' => $setup->alerts['B']->id]));
        }
        $this->assertSame(0, $sink->count());
        $this->assertSame(0, $DB->count_records('local_aibridge_jobs'));

        $this->assertNotEmpty($this->act($action, (int)$setup->alerts['A']->id));
    }

    /**
     * An answered alert stays answered.
     */
    public function test_closed_alert(): void {
        global $DB;
        $setup = $this->separate_groups();
        $this->setUser($setup->tutor);
        $alertid = (int)$setup->alerts['A']->id;
        $jobid = draft_nudge::execute($alertid)['jobid'];
        $DB->set_field('local_aibridge_alerts', 'status', 'dismissed', ['id' => $alertid]);
        $this->expectOutputRegex('/failed/');
        jobs::run($jobid);
        $this->assertSame('failed', $DB->get_field('local_aibridge_jobs', 'status', ['id' => $jobid]));
        $this->assertSame('dismissed', $DB->get_field('local_aibridge_alerts', 'status', ['id' => $alertid]));
        try {
            draft_nudge::execute($alertid);
            $this->fail('The alert is closed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('erroralertclosed', $e->errorcode);
        }
    }

    /**
     * A waiting job checks the role again when it runs.
     */
    public function test_job_after_role_loss(): void {
        global $DB;
        $setup = $this->separate_groups();
        $this->setUser($setup->tutor);
        $kept = draft_nudge::execute((int)$setup->alerts['A']->id)['jobid'];
        jobs::run($kept);
        $this->assertSame('done', $DB->get_field('local_aibridge_jobs', 'status', ['id' => $kept]));
        $this->assertSame('drafted', $DB->get_field('local_aibridge_alerts', 'status', ['id' => $setup->alerts['A']->id]));

        $DB->set_field('local_aibridge_alerts', 'status', 'open', ['id' => $setup->alerts['A']->id]);
        $lost = draft_nudge::execute((int)$setup->alerts['A']->id)['jobid'];
        role_unassign_all(['userid' => $setup->tutor->id, 'contextid' => $setup->context->id]);
        $this->expectOutputRegex('/failed/');
        jobs::run($lost);
        $this->assertSame('failed', $DB->get_field('local_aibridge_jobs', 'status', ['id' => $lost]));
        $this->assertSame('open', $DB->get_field('local_aibridge_alerts', 'status', ['id' => $setup->alerts['A']->id]));
    }

    /**
     * Questions in plain language cover the same learners as the dashboard and need the right to use AI.
     */
    public function test_plain_language_query(): void {
        global $DB;
        $setup = $this->separate_groups();
        $this->setUser($setup->tutor);
        $rows = json_decode(nl_query::execute($setup->context->id, 'How many events?')['rows'], true);
        $this->assertEquals([12], array_column($rows, 'value'));

        // One figure for everything, and none for a time without data.
        $spec = nl_query_builder::validate(['metric' => 'events', 'groupby' => 'none'])['spec'];
        $courseids = [(int)$setup->course->id];
        $this->assertEquals([24], array_column(nl_query_builder::run($spec, $courseids)['rows'], 'value'));
        $this->assertSame([], nl_query_builder::run($spec, $courseids, time() - YEARSECS)['rows']);

        assign_capability(
            'local/aibridge:useai',
            CAP_PROHIBIT,
            $DB->get_field('role', 'id', ['shortname' => 'teacher']),
            $setup->context->id,
            true
        );
        $this->expectException(\required_capability_exception::class);
        nl_query::execute($setup->context->id, 'How many events?');
    }

    /**
     * What a colleague sees of hidden activities is not passed on, and quiz statistics need the quiz report capability.
     */
    public function test_hidden_activities(): void {
        global $DB;
        $setup = $this->separate_groups();
        $gen = $this->getDataGenerator();
        $gen->create_module('quiz', ['course' => $setup->course->id, 'name' => 'Hidden quiz', 'visible' => 0]);
        $gen->create_module('quiz', ['course' => $setup->course->id, 'name' => 'Open quiz']);
        $page = $gen->create_module('page', ['course' => $setup->course->id, 'visible' => 0,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        foreach (get_enrolled_users($setup->context, 'mod/quiz:attempt') as $learner) {
            $gen->get_plugin_generator('local_aibridge')->create_metric(['courseid' => $setup->course->id,
                'userid' => $learner->id, 'cmid' => $page->cmid]);
        }
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('moodle/course:viewhiddenactivities', CAP_PROHIBIT, $roleid, $setup->context->id, true);
        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $roleid, $setup->context->id, true);

        $this->setUser($setup->lead);
        $this->assertCount(2, $this->widget($setup->course, 'psychometrics')['quizzes']);
        $this->assertCount(1, $this->widget($setup->course, 'friction')['items']);

        $this->setUser($setup->tutor);
        $this->assertSame(['Open quiz'], array_column($this->widget($setup->course, 'psychometrics')['quizzes'], 'name'));
        $this->assertSame([], $this->widget($setup->course, 'friction')['items']);

        assign_capability('mod/quiz:viewreports', CAP_PROHIBIT, $roleid, $setup->context->id, true);
        $this->assertSame([], $this->widget($setup->course, 'psychometrics')['quizzes']);
    }

    /**
     * Distractor repair works with questions the teacher may edit, not with those of another course.
     */
    public function test_question_of_other_course(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $own = $gen->create_course();
        $questions = [];
        foreach ([$own, $gen->create_course()] as $course) {
            $bank = $gen->create_module('qbank', ['course' => $course->id]);
            $qgen = $gen->get_plugin_generator('core_question');
            $category = $qgen->create_question_category(['contextid' => \context_module::instance($bank->cmid)->id]);
            $question = $qgen->create_question('multichoice', 'one_of_four', ['category' => $category->id]);
            $weak = $DB->get_fieldset_select('question_answers', 'id', 'question = ? AND fraction <= 0', [$question->id]);
            $questions[] = ['id' => (int)$question->id, 'weak' => array_map('intval', $weak)];
        }
        $this->setUser($gen->create_and_enrol($own, 'editingteacher'));
        $context = \context_course::instance($own->id);

        $jobid = generate_content::execute(
            (int)$own->id,
            'distractors',
            0,
            '',
            '',
            5,
            $questions[0]['id'],
            $questions[0]['weak']
        )['jobid'];
        jobs::run($jobid);
        $this->assertSame('done', $DB->get_field('local_aibridge_jobs', 'status', ['id' => $jobid]));

        // A job that was stored in another way is refused when it runs.
        $jobid = jobs::queue('distractors', ['questionid' => $questions[1]['id'], 'weak' => $questions[1]['weak']], $context->id);
        $this->expectOutputRegex('/failed/');
        jobs::run($jobid);
        $job = $DB->get_record('local_aibridge_jobs', ['id' => $jobid]);
        $this->assertSame('failed', $job->status);
        $this->assertNull($job->result);

        $this->expectException(\moodle_exception::class);
        generate_content::execute((int)$own->id, 'distractors', 0, '', '', 5, $questions[1]['id'], $questions[1]['weak']);
    }

    /**
     * Report pages open with their own capability, settings pages still need site configuration.
     */
    public function test_admin_pages(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        $roleid = $gen->create_role();
        assign_capability('local/aibridge:managedlq', CAP_ALLOW, $roleid, SYSCONTEXTID);
        role_assign($roleid, $user->id, SYSCONTEXTID);
        $this->setUser($user);
        $root = admin_get_root(true, false);
        $this->assertTrue($root->locate('local_aibridge_operations')->check_access());
        $this->assertFalse($root->locate('local_aibridge_audit')->check_access());
        $this->assertNull($root->locate('local_aibridge_ai'));
    }

    /**
     * The clicks of teachers count neither in the summary nor in the heatmap.
     */
    public function test_teachers_are_not_counted(): void {
        $setup = $this->separate_groups();
        $plugin = $this->getDataGenerator()->get_plugin_generator('local_aibridge');
        foreach ([$setup->lead, $setup->tutor] as $user) {
            $plugin->create_metric(['courseid' => $setup->course->id, 'userid' => $user->id, 'events' => 50, 'writes' => 9]);
        }
        $this->setUser($setup->lead);
        $summary = $this->widget($setup->course, 'summary');
        $this->assertSame([6, 6, 24], [$summary['learners'], $summary['active'], $summary['events']]);
        $this->assertSame(24, array_sum(array_map(
            static fn($day) => array_sum(array_column($day, 'events')),
            $this->widget($setup->course, 'heatmap')['cells']
        )));
    }

    /**
     * A group for messages separates nobody: it opens neither figures nor alerts of the people in it.
     */
    public function test_message_groups_give_no_access(): void {
        $setup = $this->separate_groups();
        $gen = $this->getDataGenerator();
        $lunch = $gen->create_group(['courseid' => $setup->course->id, 'name' => 'Lunch table', 'participation' => 0]);
        foreach ([$setup->tutor, $setup->learners['B']] as $person) {
            $gen->create_group_member(['groupid' => $lunch->id, 'userid' => $person->id]);
        }
        $this->setUser($setup->tutor);
        $alerts = $this->widget($setup->course, 'alerts')['items'];
        $this->assertSame([(int)$setup->alerts['A']->id], array_column($alerts, 'id'));
        $this->assertSame(3, $this->widget($setup->course, 'summary')['learners']);
        foreach (
            [
                fn() => $this->widget($setup->course, 'summary', (int)$lunch->id),
                fn() => send_nudge::execute((int)$setup->alerts['B']->id, 'dismiss'),
                fn() => draft_nudge::execute((int)$setup->alerts['B']->id),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('A person of another group was reached.');
            } catch (\required_capability_exception $e) {
                $this->assertSame('nopermissions', $e->errorcode);
            }
        }
    }

    /**
     * Two teachers press Send at the same moment: the learner gets one message.
     */
    public function test_one_message_for_an_alert(): void {
        global $CFG, $DB;
        require_once(__DIR__ . '/fixtures/busy_lock_factory.php');
        $setup = $this->separate_groups();
        $this->preventResetByRollback();
        $this->setUser($setup->lead);
        $alertid = (int)$setup->alerts['A']->id;
        $sink = $this->redirectMessages();
        $CFG->lock_factory = busy_lock_factory::class;
        busy_lock_factory::$other = fn() => send_nudge::execute($alertid, 'send', 'First, p<0.05 & more');
        try {
            send_nudge::execute($alertid, 'send', 'Second');
            $this->fail('The alert was closed in the meantime.');
        } catch (\moodle_exception $e) {
            $this->assertSame('erroralertclosed', $e->errorcode);
        }
        $this->assertSame(['First, p<0.05 & more'], array_column($sink->get_messages(), 'fullmessage'));
        $this->assertSame('sent', $DB->get_field('local_aibridge_alerts', 'status', ['id' => $alertid]));
    }

    /**
     * A limit below two learners would show the figures of one person.
     *
     * @param int $limit
     * @testWith [0]
     *           [1]
     *           [-3]
     */
    public function test_no_figures_of_one_person(int $limit): void {
        $setup = $this->separate_groups();
        set_config('mink', $limit, 'local_aibridge');
        $gen = $this->getDataGenerator();
        $solo = $gen->create_group(['courseid' => $setup->course->id, 'name' => 'Repeaters']);
        $gen->create_group_member(['groupid' => $solo->id, 'userid' => $setup->learners['A']->id]);
        $this->setUser($setup->lead);
        $summary = $this->widget($setup->course, 'summary', (int)$solo->id);
        $this->assertSame([1, null, null, null], [$summary['learners'], $summary['active'], $summary['events'],
            $summary['writes']]);
        $heatmap = $this->widget($setup->course, 'heatmap', (int)$solo->id);
        $this->assertSame([1, 0], [$heatmap['suppressed'], $heatmap['max']]);
        $rows = json_decode(nl_query::execute($setup->context->id, 'How many events?')['rows'], true);
        $this->assertEquals([24], array_column($rows, 'value'));
    }
}
