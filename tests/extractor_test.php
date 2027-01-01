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

use local_aibridge\context\extractor;

/**
 * Source text of activities, as a learner and as a teacher.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\context\extractor
 */
final class extractor_test extends \advanced_testcase {
    /**
     * Source text of an activity for a user.
     *
     * @param \stdClass $user
     * @param \stdClass $module Instance from the data generator.
     * @return string
     */
    private function text_for(\stdClass $user, \stdClass $module): string {
        $this->setUser($user);
        return extractor::from_cm(get_fast_modinfo($module->course)->get_cm($module->cmid));
    }

    /**
     * The brief, the task and the rubric of an assignment follow what the assignment page shows a learner.
     */
    public function test_assignment(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'teacher');
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Essay', 'intro' => 'Secret brief',
            'alwaysshowdescription' => 0, 'allowsubmissionsfromdate' => time() + DAYSECS, 'duedate' => 0, 'cutoffdate' => 0]);
        $DB->update_record('assign', (object)['id' => $assign->id, 'activity' => 'Secret task', 'activityformat' => FORMAT_HTML]);
        $context = \context_module::instance($assign->cmid);
        $gen->get_plugin_generator('gradingform_rubric')->get_test_rubric($context, 'mod_assign', 'submissions');
        $definition = $DB->get_record('grading_definitions', [], '*', MUST_EXIST);
        $DB->update_record('grading_definitions', (object)['id' => $definition->id, 'status' => 20,
            'options' => json_encode(['alwaysshowdefinition' => 0])]);

        $text = $this->text_for($student, $assign);
        $this->assertStringContainsString('Essay', $text);
        foreach (['Secret brief', 'Secret task', 'Spelling is important'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text);
            $this->assertStringContainsString($hidden, $this->text_for($teacher, $assign));
        }

        // Everything is open now.
        $DB->set_field('assign', 'allowsubmissionsfromdate', time() - DAYSECS, ['id' => $assign->id]);
        $DB->set_field('grading_definitions', 'options', json_encode(['alwaysshowdefinition' => 1]), ['id' => $definition->id]);
        $text = $this->text_for($student, $assign);
        foreach (['Secret brief', 'Secret task', 'Spelling is important'] as $shown) {
            $this->assertStringContainsString($shown, $text);
        }

        // A rubric that is still being written is for teachers only.
        $DB->set_field('grading_definitions', 'status', 10, ['id' => $definition->id]);
        $this->assertStringNotContainsString('Spelling is important', $this->text_for($student, $assign));
        $this->assertStringContainsString('Spelling is important', $this->text_for($teacher, $assign));
    }

    /**
     * A learner gets the lesson pages they have worked through, and none of a closed or locked lesson.
     */
    public function test_lesson(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'teacher');
        $lesson = $gen->create_module('lesson', ['course' => $course->id]);
        $lgen = $gen->get_plugin_generator('mod_lesson');
        $pages = [];
        foreach (['First part', 'Second part'] as $text) {
            $pages[] = $lgen->create_content($lesson, ['contents_editor' => ['text' => $text, 'format' => FORMAT_HTML,
                'itemid' => 0]]);
        }
        $this->assertSame('', $this->text_for($student, $lesson));
        $DB->insert_record('lesson_branch', (object)['lessonid' => $lesson->id, 'userid' => $student->id,
            'pageid' => $pages[0]->id, 'retry' => 0, 'flag' => 0, 'timeseen' => time(), 'nextpageid' => $pages[1]->id]);
        $text = $this->text_for($student, $lesson);
        $this->assertStringContainsString('First part', $text);
        $this->assertStringNotContainsString('Second part', $text);
        $this->assertStringContainsString('Second part', $this->text_for($teacher, $lesson));

        $DB->set_field('lesson', 'deadline', time() - HOURSECS, ['id' => $lesson->id]);
        $this->assertSame('', $this->text_for($student, $lesson));
        $DB->update_record('lesson', (object)['id' => $lesson->id, 'deadline' => 0, 'usepassword' => 1,
            'password' => 'open-sesame']);
        $this->assertSame('', $this->text_for($student, $lesson));
        $this->assertStringContainsString('First part', $this->text_for($teacher, $lesson));
    }

    /**
     * Separate groups of a forum: a group for messages does not open the discussions of its members.
     */
    public function test_forum_groups(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $forum = $gen->create_module('forum', ['course' => $course->id, 'intro' => 'Talk here', 'groupmode' => SEPARATEGROUPS]);
        $zoe = $gen->create_and_enrol($course, 'student');
        $jan = $gen->create_and_enrol($course, 'student');
        $own = $gen->create_group(['courseid' => $course->id, 'name' => 'Lab 1']);
        $lunch = $gen->create_group(['courseid' => $course->id, 'name' => 'Lunch table', 'participation' => 0]);
        $gen->create_group_member(['groupid' => $own->id, 'userid' => $zoe->id]);
        $gen->create_group_member(['groupid' => $lunch->id, 'userid' => $zoe->id]);
        foreach (['Lab report' => $own->id, 'Lunch plans' => $lunch->id, 'Welcome to all' => -1] as $name => $groupid) {
            $gen->get_plugin_generator('mod_forum')->create_discussion(['course' => $course->id, 'forum' => $forum->id,
                'userid' => $jan->id, 'groupid' => $groupid, 'name' => $name]);
        }
        $text = $this->text_for($zoe, $forum);
        $this->assertStringContainsString('Lab report', $text);
        $this->assertStringContainsString('Welcome to all', $text);
        $this->assertStringNotContainsString('Lunch plans', $text);
    }

    /**
     * Answers of a question and answer forum reach the model only for people who may read them.
     */
    public function test_question_and_answer_forum(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $forum = $gen->create_module('forum', ['course' => $course->id, 'intro' => 'Answer first', 'type' => 'qanda']);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $jan = $gen->create_and_enrol($course, 'student');
        $zoe = $gen->create_and_enrol($course, 'student');
        $fgen = $gen->get_plugin_generator('mod_forum');
        $discussion = $fgen->create_discussion(['course' => $course->id, 'forum' => $forum->id, 'userid' => $teacher->id,
            'message' => 'Which is larger?']);
        $post = ['discussion' => $discussion->id, 'parent' => $discussion->firstpost];
        $fgen->create_post($post + ['userid' => $jan->id, 'message' => 'The mean is larger']);

        $text = $this->text_for($zoe, $forum);
        $this->assertStringContainsString('Which is larger?', $text);
        $this->assertStringNotContainsString('The mean is larger', $text);
        $this->assertStringContainsString('The mean is larger', $this->text_for($teacher, $forum));

        $own = $fgen->create_post($post + ['userid' => $zoe->id, 'message' => 'I say the median']);
        $text = $this->text_for($zoe, $forum);
        $this->assertStringContainsString('I say the median', $text);
        $this->assertStringNotContainsString('The mean is larger', $text);
        // The answer can no longer be changed.
        $DB->set_field('forum_posts', 'created', time() - $CFG->maxeditingtime - 1, ['id' => $own->id]);
        $this->assertStringContainsString('The mean is larger', $this->text_for($zoe, $forum));

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/forum:viewdiscussion', CAP_PROHIBIT, $roleid, \context_module::instance($forum->cmid)->id, true);
        $this->assertSame('Answer first', $this->text_for($zoe, $forum));
    }
}
