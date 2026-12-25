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
use local_aibridge\analytics\nl_query_builder;
use local_aibridge\analytics\psychometrics;
use local_aibridge\privacy\k_anonymity;

/**
 * Tests of the analytics calculations.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\analytics\psychometrics
 * @covers     \local_aibridge\analytics\anomaly_detector
 * @covers     \local_aibridge\analytics\nl_query_builder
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
        set_config('mink', 1, 'local_aibridge');
        $gen = $this->getDataGenerator();
        $plugin = $gen->get_plugin_generator('local_aibridge');
        $courseids = [];
        for ($i = 0; $i < 12; $i++) {
            $course = $gen->create_course(['shortname' => 'A & B ' . $i]);
            $courseids[] = (int)$course->id;
            $user = $gen->create_and_enrol($course, 'student');
            $plugin->create_metric(['courseid' => $course->id, 'userid' => $user->id, 'events' => 4]);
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
    }
}
