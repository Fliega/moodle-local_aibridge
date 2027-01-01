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

use local_aibridge\analytics\anomaly_detector;
use local_aibridge\analytics\engagement;
use local_aibridge\analytics\nl_query_builder;
use local_aibridge\analytics\psychometrics;
use local_aibridge\privacy\k_anonymity;

/**
 * Tests of the analytics calculations.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\analytics\psychometrics
 * @covers     \local_aibridge\analytics\anomaly_detector
 * @covers     \local_aibridge\analytics\engagement
 * @covers     \local_aibridge\analytics\nl_query_builder
 * @covers     \local_aibridge\analytics\resource_attribution
 * @covers     \local_aibridge\client\router
 * @covers     \local_aibridge\local\jobs
 */
final class analytics_test extends \advanced_testcase {
    /**
     * Facility, discrimination and reliability on a known score matrix.
     */
    public function test_psychometrics(): void {
        $scores = [];
        for ($u = 1; $u <= 20; $u++) {
            // Items 1, 2, 4, 5 follow ability; item 3 is only right for weak learners.
            $scores[$u] = [1 => $u > 6 ? 1.0 : 0.0, 2 => $u > 12 ? 1.0 : 0.0, 3 => $u <= 5 ? 1.0 : 0.0,
                4 => $u > 3 ? 1.0 : 0.0, 5 => $u > 9 ? 1.0 : 0.0];
        }
        $result = psychometrics::compute($scores, [], [1 => 11, 2 => 12, 3 => 13, 4 => 14, 5 => 15]);
        $items = array_column($result['items'], null, 'slot');
        $this->assertSame(20, $result['attempts']);
        $this->assertEqualsWithDelta(0.7, $items[1]['facility'], 0.001);
        $this->assertGreaterThan(0.5, $items[2]['discrimination']);
        $this->assertLessThan(0, $items[3]['discrimination']);
        $this->assertTrue($items[3]['flag']);
        $this->assertNotNull($result['sem']);
    }

    /**
     * A clear drop gives a strongly negative z, normal variation does not.
     */
    public function test_anomaly_score(): void {
        $history = array_fill(0, 28, 10.0);
        $history[3] = 14.0;
        $history[9] = 7.0;
        $this->assertLessThan(-2, anomaly_detector::score($history, array_fill(0, 7, 1.0), 0.3)['z']);
        $this->assertGreaterThan(-2, anomaly_detector::score($history, array_fill(0, 7, 9.5), 0.3)['z']);
    }

    /**
     * Raw SQL, unknown fields and person-level grouping never pass validation.
     */
    public function test_nl_validation(): void {
        $ok = nl_query_builder::validate(['metric' => 'quiz_attempts', 'groupby' => 'activity', 'window' => ['days' => 14],
            'filters' => ['activitytype' => 'quiz'], 'compare' => 'previous_window']);
        $this->assertSame('quiz_attempts', $ok['spec']['metric']);
        $bad = nl_query_builder::validate(['metric' => 'events; DROP TABLE x', 'groupby' => 'm.userid', 'sql' => 'SELECT 1',
            'filters' => ['userid' => 3]]);
        $this->assertNull($bad['spec']);
        $this->assertEqualsCanonicalizing([
            get_string('nlproblemkey', 'local_aibridge', 'sql'),
            get_string('nlproblemmetric', 'local_aibridge'),
            get_string('nlproblemgroupby', 'local_aibridge'),
            get_string('nlproblemfilter', 'local_aibridge', 'userid'),
        ], $bad['errors']);
    }

    /**
     * Running a spec only counts learners and hides small groups.
     */
    public function test_nl_run_k_anonymity(): void {
        $this->resetAfterTest();
        set_config('mink', 3, 'local_aibridge');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $plugin = $gen->get_plugin_generator('local_aibridge');
        $quiz = $gen->create_module('quiz', ['course' => $course->id]);
        $page = $gen->create_module('page', ['course' => $course->id]);
        for ($i = 0; $i < 4; $i++) {
            $student = $gen->create_and_enrol($course, 'student');
            $plugin->create_metric(['courseid' => $course->id, 'userid' => $student->id, 'cmid' => $quiz->cmid,
                'activitytype' => 'quiz', 'events' => 5, 'writes' => 2]);
            if ($i < 2) {
                $plugin->create_metric(['courseid' => $course->id, 'userid' => $student->id, 'cmid' => $page->cmid,
                    'activitytype' => 'resource', 'events' => 3]);
            }
        }
        $plugin->create_metric(['courseid' => $course->id, 'userid' => $teacher->id, 'cmid' => $quiz->cmid,
            'activitytype' => 'quiz', 'events' => 100]);
        $spec = nl_query_builder::validate(['metric' => 'events', 'groupby' => 'activity', 'window' => ['days' => 7]])['spec'];
        $result = nl_query_builder::run($spec, [(int)$course->id]);
        $this->assertCount(1, $result['rows'], 'The page with two learners is hidden.');
        $this->assertSame(1, $result['suppressed']);
        $this->assertEquals(20, $result['rows'][0]['value'], 'The teacher is not counted.');
    }

    /**
     * Rows describing fewer than k learners keep their place but lose their values.
     */
    public function test_k_anonymity_suppress(): void {
        $this->resetAfterTest();
        $rows = [['learners' => 3, 'v' => 3], ['learners' => 7, 'v' => 4], (object)['learners' => 5, 'v' => 9]];
        $result = k_anonymity::suppress($rows, 'learners', ['v'], 5);
        $this->assertSame(1, $result['suppressed']);
        $this->assertSame(['learners' => null, 'v' => null, 'suppressed' => true], $result['rows'][0]);
        $this->assertSame(['learners' => 7, 'v' => 4, 'suppressed' => false], $result['rows'][1]);
        $this->assertSame(9, $result['rows'][2]->v);
        // Without an epsilon the counts are exact; with one they stay non-negative.
        $this->assertSame(12.0, k_anonymity::noise(12.0, 0.0));
        for ($i = 0; $i < 50; $i++) {
            $this->assertGreaterThan(-0.0001, k_anonymity::noise(1.0, 0.5));
        }
    }

    /**
     * Only the rows that are returned get a name, whatever the number of activities.
     */
    public function test_nl_labels_are_plain_and_cheap(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('mink', 2, 'local_aibridge');
        $gen = $this->getDataGenerator();
        $plugin = $gen->get_plugin_generator('local_aibridge');
        $courseids = [];
        for ($i = 0; $i < 12; $i++) {
            $course = $gen->create_course(['shortname' => 'A & B ' . $i]);
            $courseids[] = (int)$course->id;
            for ($j = 0; $j < 2; $j++) {
                $user = $gen->create_and_enrol($course, 'student');
                $plugin->create_metric(['courseid' => $course->id, 'userid' => $user->id, 'events' => 4]);
            }
        }
        $this->setAdminUser();
        $spec = fn(int $limit) => nl_query_builder::validate(
            ['metric' => 'events', 'groupby' => 'course', 'limit' => $limit]
        )['spec'];
        $reads = [];
        foreach ([1, 10] as $limit) {
            $start = $DB->perf_get_reads();
            $rows = nl_query_builder::run($spec($limit), $courseids)['rows'];
            $reads[] = $DB->perf_get_reads() - $start;
            $this->assertCount($limit, $rows);
            $this->assertStringStartsWith('A & B ', $rows[0]['label']);
        }
        $this->assertLessThanOrEqual($reads[0], $reads[1]);
        $this->assertNull(nl_query_builder::validate(['metric' => ['events']])['spec']);
        // Small models write "none" or null when a filter is not needed.
        foreach (['none', '', null, 'all'] as $value) {
            $spec = nl_query_builder::validate(['metric' => 'events', 'filters' => ['activitytype' => $value]])['spec'];
            $this->assertSame([], $spec['filters']);
        }
        $this->assertNull(nl_query_builder::validate(['metric' => 'events', 'filters' => ['activitytype' => 'x']])['spec']);
    }

    /**
     * Texts between questions and questions without a mark stay out; an option may contain the sign that joins options.
     */
    public function test_quiz_figures(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $questions = $gen->get_plugin_generator('core_question');
        $course = $gen->create_course();
        $quiz = $gen->create_module('quiz', ['course' => $course->id, 'questionsperpage' => 0, 'sumgrades' => 2]);
        $category = $questions->create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id]);
        $texts = ['n<30; then a t-test', 'n<30; then a z-test', 'n>30'];
        $choice = $questions->create_question('multichoice', 'one_of_four', ['category' => $category->id,
            'answer' => array_map(static fn($text) => ['text' => s($text), 'format' => FORMAT_HTML], $texts),
            'fraction' => ['1.0', '0.0', '0.0'], 'feedback' => array_fill(0, 3, ['text' => '', 'format' => FORMAT_HTML])]);
        quiz_add_quiz_question($choice->id, $quiz);
        foreach (['truefalse' => 'true', 'description' => null, 'essay' => 'plain'] as $type => $which) {
            quiz_add_quiz_question($questions->create_question($type, $which, ['category' => $category->id])->id, $quiz);
        }
        for ($i = 0; $i < 6; $i++) {
            $user = $gen->create_and_enrol($course, 'student');
            $this->setUser($user);
            $quizobj = \mod_quiz\quiz_settings::create((int)$quiz->id, (int)$user->id);
            $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
            $usage->set_preferred_behaviour('deferredfeedback');
            $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $user->id);
            quiz_start_new_attempt($quizobj, $usage, $attempt, 1, time());
            quiz_attempt_save_started($quizobj, $usage, $attempt);
            $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
            $attemptobj->process_submitted_actions(time(), false, [
                1 => ['answer' => clean_param(s($texts[$i % 2]), PARAM_NOTAGS)],
                2 => ['answer' => $i % 2 ? 0 : 1],
                4 => ['answer' => 'Text', 'answerformat' => FORMAT_PLAIN],
            ]);
            $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
            if (method_exists($attemptobj, 'process_submit')) {
                $attemptobj->process_submit(time(), false);
                $attemptobj->process_grade_submission(time());
            } else {
                $attemptobj->process_finish(time(), false);
            }
        }
        $this->setAdminUser();
        $stats = psychometrics::quiz((int)$quiz->id);
        $this->assertSame([1, 2], array_column($stats['items'], 'slot'));
        $this->assertSame([0.5, 0.5], array_column($stats['items'], 'facility'));
        $this->assertSame(1, $stats['ungraded']);
        $this->assertSame(1.0, $stats['alpha']);
        $options = array_column($stats['items'][0]['distractors'], null, 'text');
        $this->assertSame([50.0, 50.0, 0.0], array_map(static fn($text) => $options[$text]['share'], $texts));
        $this->assertSame([false, false, true], array_map(static fn($text) => $options[$text]['weak'], $texts));

        // A random slot shows different questions, so there is no list of options to judge.
        $item = psychometrics::compute([[1 => 1.0], [1 => 0.0]], [], [1 => (int)$choice->id], [1 => 3])['items'][0];
        $this->assertSame([get_string('randomslot', 'local_aibridge', 3), null], [$item['name'], $item['distractorefficiency']]);
    }

    /**
     * Only work the learner can see and really has not handed in counts as missed.
     */
    public function test_missed_deadlines(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $user = $gen->create_and_enrol($course, 'student');
        $mate = $gen->create_and_enrol($course, 'student');
        $group = $gen->create_group(['courseid' => $course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $user->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $mate->id]);
        $yesterday = time() - DAYSECS;
        $make = static fn(string $name, array $more = []) => $gen->create_module('assign', $more + ['course' => $course->id,
            'name' => $name, 'duedate' => $yesterday, 'assignsubmission_onlinetext_enabled' => 1]);
        $make('Report A & B');
        $make('Hidden', ['visible' => 0]);
        $make('On paper', ['assignsubmission_onlinetext_enabled' => 0, 'assignsubmission_file_enabled' => 0]);
        $extended = $make('Extended');
        $DB->insert_record('assign_user_flags', ['assignment' => $extended->id, 'userid' => $user->id, 'locked' => 0, 'mailed' => 0,
            'extensionduedate' => time() + DAYSECS, 'workflowstate' => '', 'allocatedmarker' => 0]);
        $team = $make('Team work', ['teamsubmission' => 1]);
        $DB->insert_record('assign_submission', ['assignment' => $team->id, 'userid' => 0, 'groupid' => $group->id,
            'status' => 'submitted', 'timecreated' => time(), 'timemodified' => time(), 'attemptnumber' => 0, 'latest' => 1]);
        $quiz = $gen->create_module('quiz', ['course' => $course->id, 'name' => 'Quiz', 'timeclose' => $yesterday]);
        $this->assertEqualsCanonicalizing(
            ['Report A & B', 'Quiz'],
            engagement::missed_deadlines((int)$course->id, (int)$user->id)
        );
        $DB->insert_record('quiz_overrides', ['quiz' => $quiz->id, 'userid' => $user->id, 'timeclose' => time() + DAYSECS]);
        $this->assertSame(['Report A & B'], engagement::missed_deadlines((int)$course->id, (int)$user->id));
    }

    /**
     * A day has the same date in every time zone.
     */
    public function test_nl_days(): void {
        $this->resetAfterTest();
        $this->setTimezone('America/New_York');
        set_config('mink', 2, 'local_aibridge');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $time = gmmktime(15, 0, 0, 3, 10, 2026);
        for ($i = 0; $i < 2; $i++) {
            $user = $gen->create_and_enrol($course, 'student');
            $gen->get_plugin_generator('local_aibridge')->create_metric(['courseid' => $course->id, 'userid' => $user->id,
                'hourstart' => $time]);
        }
        $spec = nl_query_builder::validate(['metric' => 'events', 'groupby' => 'day'])['spec'];
        $rows = nl_query_builder::run($spec, [(int)$course->id], $time + DAYSECS)['rows'];
        $this->assertSame(['10 March 2026'], array_map('trim', array_column($rows, 'label')));
    }

    /**
     * The grade of a course counts against the maximum of the work that was marked, as in the gradebook.
     */
    public function test_course_grades(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        foreach ([15, null] as $mark) {
            $item = new \grade_item($this->getDataGenerator()->create_grade_item([
                'courseid' => $course->id,
                'grademax' => 20,
            ]), false);
            if ($mark !== null) {
                $item->update_final_grade($user->id, $mark);
            }
        }
        grade_regrade_final_grades($course->id);
        $grades = analytics\resource_attribution::course_grades((int)$course->id, [(int)$user->id]);
        $this->assertEqualsWithDelta(0.75, $grades[$user->id], 0.001);
    }

    /**
     * A drafted message loses the subject line and the placeholder for the name, and nothing else.
     */
    public function test_clean_message(): void {
        $text = "Dear Mateo,\n\nis everything all right? Write to me [or come by].\n\nBest wishes";
        $this->assertSame($text, local\jobs::clean_message("Subject: Checking in\n\n{$text}\n[Your Name]\n"));
        $this->assertSame($text, local\jobs::clean_message('"' . $text . '"'));
        $this->assertSame($text, local\jobs::clean_message($text));
    }

    /**
     * People read the name of the model, not the name of the interface.
     */
    public function test_label(): void {
        $this->assertSame('llama3.1:8b', client\router::label('openai', 'llama3.1:8b'));
        $this->assertSame(get_string('backend_openai', 'local_aibridge'), client\router::label('openai', ''));
        $this->assertSame(get_string('backend_core_ai', 'local_aibridge'), client\router::label('core_ai', 'x'));
    }
}
