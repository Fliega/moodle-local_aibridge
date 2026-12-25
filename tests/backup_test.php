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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * Backup and restore of activity counts and alerts.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_local_aibridge_plugin
 * @covers     \restore_local_aibridge_plugin
 */
final class backup_test extends \advanced_testcase {
    /** @var int A full hour in the past. */
    private const HOUR = 1764579600;

    /**
     * A course with one quiz, activity of a learner and an alert with a message.
     *
     * @return array Course, learner, teacher and quiz.
     */
    private function setup_course(): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $learner = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $quiz = $gen->create_module('quiz', ['course' => $course->id]);
        $plugin = $gen->get_plugin_generator('local_aibridge');
        $row = ['courseid' => $course->id, 'userid' => $learner->id, 'hourstart' => self::HOUR];
        $plugin->create_metric($row + ['cmid' => $quiz->cmid, 'activitytype' => 'quiz', 'events' => 7, 'writes' => 2]);
        $plugin->create_metric($row + ['events' => 3]);
        // An activity that is no longer in the course.
        $plugin->create_metric($row + ['cmid' => $quiz->cmid + 1000, 'events' => 5]);
        $alert = $plugin->create_alert(['courseid' => $course->id, 'userid' => $learner->id]);
        $DB->update_record('local_aibridge_alerts', (object)['id' => $alert->id, 'status' => 'sent',
            'draft' => 'Dear Ann, p<0.05 & more', 'senderid' => $teacher->id, 'auditid' => 99]);
        return [$course, $learner, $teacher, $quiz];
    }

    /**
     * Backs a course up and restores it.
     *
     * @param int $courseid
     * @param bool $users Whether user data is included.
     * @param int $target Course to restore into, 0 for a new one.
     * @param bool $anonymize
     * @return int Course id of the copy.
     */
    private function copy_course(int $courseid, bool $users, int $target = 0, bool $anonymize = false): int {
        global $USER;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $courseid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(\base_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($users);
        $bc->get_plan()->get_setting('anonymize')->set_status(\base_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('anonymize')->set_value($anonymize);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $newid = $target ?: \restore_dbops::create_new_course('Copy', 'copy' . $backupid, 1);
        $rc = new \restore_controller(
            $backupid,
            $newid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            $target ? \backup::TARGET_EXISTING_ADDING : \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_value($users);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return $newid;
    }

    /**
     * Counts follow their activity, alerts keep message and sender.
     */
    public function test_with_users(): void {
        global $DB;
        [$course, $learner, $teacher] = $this->setup_course();
        $newid = $this->copy_course((int)$course->id, true);

        $rows = array_values($DB->get_records('local_aibridge_metrics', ['courseid' => $newid], 'cmid'));
        $this->assertCount(2, $rows);
        $cms = get_fast_modinfo($newid)->get_instances_of('quiz');
        $this->assertSame([0, (int)reset($cms)->id], array_map(static fn($r) => (int)$r->cmid, $rows));
        $this->assertSame([3, 7], array_map(static fn($r) => (int)$r->events, $rows));
        $this->assertSame([self::HOUR, self::HOUR], array_map(static fn($r) => (int)$r->hourstart, $rows));
        $this->assertEquals($learner->id, $rows[1]->userid);

        $alert = $DB->get_record('local_aibridge_alerts', ['courseid' => $newid], '*', MUST_EXIST);
        $this->assertSame('Dear Ann, p<0.05 & more', $alert->draft);
        $this->assertSame('sent', $alert->status);
        $this->assertEquals([$learner->id, $teacher->id, 0], [$alert->userid, $alert->senderid, $alert->auditid]);

        // The original stays as it was.
        $this->assertSame(3, $DB->count_records('local_aibridge_metrics', ['courseid' => $course->id]));
        $this->assertSame(1, $DB->count_records('local_aibridge_alerts', ['courseid' => $course->id]));
    }

    /**
     * A copy without user data holds nothing about learners.
     */
    public function test_without_users(): void {
        global $DB;
        [$course] = $this->setup_course();
        $newid = $this->copy_course((int)$course->id, false);
        $this->assertSame(0, $DB->count_records('local_aibridge_metrics', ['courseid' => $newid]));
        $this->assertSame(0, $DB->count_records('local_aibridge_alerts', ['courseid' => $newid]));
    }

    /**
     * Restoring into the same course adds no course level count or alert twice.
     */
    public function test_into_existing_course(): void {
        global $DB;
        [$course] = $this->setup_course();
        $this->copy_course((int)$course->id, true, (int)$course->id);
        $this->assertSame(1, $DB->count_records('local_aibridge_metrics', ['courseid' => $course->id, 'cmid' => 0]));
        $this->assertSame(1, $DB->count_records('local_aibridge_alerts', ['courseid' => $course->id]));
        $this->assertSame(0, $DB->count_records_select('local_aibridge_metrics', 'cmid < 0'));
    }

    /**
     * An anonymised backup has no message, because it addresses the learner by name.
     */
    public function test_anonymised(): void {
        global $DB;
        [$course] = $this->setup_course();
        $newid = $this->copy_course((int)$course->id, true, 0, true);
        $this->assertNull($DB->get_field('local_aibridge_alerts', 'draft', ['courseid' => $newid], MUST_EXIST));
    }
}
