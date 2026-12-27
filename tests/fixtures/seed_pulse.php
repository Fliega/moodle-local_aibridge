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

/**
 * Creates a course with learners, groups, a quiz and five weeks of events for the test plan.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

[$options, $unrecognised] = cli_get_params(
    ['help' => false, 'password' => '', 'learners' => 60, 'events' => 8],
    ['h' => 'help']
);
if ($options['help'] || $unrecognised || $options['password'] === '') {
    cli_writeln('Creates a course with separate groups, a finished quiz and 35 days of events for the test plan.');
    cli_writeln('Options: --password=<for all new users> [--learners=60] [--events=8 (a day and learner)]');
    exit($options['help'] ? 0 : 1);
}
if (!$CFG->debugdeveloper) {
    cli_error('This script is for test sites only. Set debugging to DEVELOPER first.');
}

\core\session\manager::set_user(get_admin());
mt_srand(5);
$generator = new testing_data_generator();
$questions = $generator->get_plugin_generator('core_question');
$run = userdate(time(), '%y%m%d%H%M%S');
$course = $generator->create_course(['fullname' => 'Statistics A & B ' . $run, 'shortname' => 'PULSE' . $run,
    'groupmode' => SEPARATEGROUPS, 'startdate' => time() - 40 * DAYSECS]);

$people = [];
foreach (['teacher' => 'editingteacher', 'tutor' => 'teacher', 'nogroup' => 'teacher'] as $name => $role) {
    $people[$name] = $generator->create_user(['username' => $name . $run, 'firstname' => ucfirst($name), 'lastname' => 'Pulse',
        'password' => $options['password']]);
    $generator->enrol_user($people[$name]->id, $course->id, $role);
}
$groups = [];
foreach (['Lab 1', 'Lab "B" & co', 'Lab 3', 'Lab 4'] as $name) {
    $groups[] = $generator->create_group(['courseid' => $course->id, 'name' => $name]);
}
$generator->create_group_member(['groupid' => $groups[0]->id, 'userid' => $people['tutor']->id]);
$firstnames = ['Anna', 'Søren', 'Οδυσσέας', 'Мария', '王', 'Aïcha', 'Zoë', 'Jürgen'];
$lastnames = ["O'Brien", 'Şahin', 'Nguyễn', 'Müller-Lüdenscheidt', 'al-Khatib', 'Петрова'];
$learners = [];
for ($i = 1; $i <= (int)$options['learners']; $i++) {
    $learner = $generator->create_user(['username' => 'p' . $i . 'x' . $run, 'firstname' => $firstnames[$i % 8],
        'lastname' => $lastnames[$i % 6] . ' ' . $i, 'idnumber' => '20-' . (900100 + $i), 'password' => $options['password']]);
    $generator->enrol_user($learner->id, $course->id, 'student');
    $generator->create_group_member(['groupid' => $groups[$i % 4]->id, 'userid' => $learner->id]);
    $learners[] = $learner;
}

// Activities. The assignments show what counts as a missed deadline.
$text = '<p>A sample with n&lt;30 is small. A result with p&lt;0.05 is called significant. The mean is the sum divided by the '
    . 'number of values. The median is the value in the middle. Anna O\'Brien 9 wrote this example.</p>';
$module = static fn(string $type, array $record) => $generator->create_module($type, $record + ['course' => $course->id]);
$cms = [
    'page' => $module('page', ['name' => 'Small samples: n<30 & more', 'content' => $text])->cmid,
    'forum' => $module('forum', ['name' => 'Questions'])->cmid,
    'assign' => $module('assign', ['name' => 'Report 1', 'duedate' => time() - 2 * DAYSECS])->cmid,
];
$module('assign', ['name' => 'Hidden report', 'duedate' => time() - 2 * DAYSECS, 'visible' => 0]);
$quiz = $module('quiz', ['name' => 'Quiz 1', 'sumgrades' => 0, 'grade' => 10, 'questionsperpage' => 0, 'attempts' => 0]);
$cms['quiz'] = $quiz->cmid;

// Questions: options with "; " and "<", one option nobody takes, a text without a question, an essay.
$category = $questions->create_question_category(['contextid' => context_module::instance($quiz->cmid)->id]);
$choices = [
    ['n<30; then a t-test', 'n<30; then a z-test', 'n>30; then a guess', 'Nobody takes this'],
    ['The mean', 'The median', 'The mode', 'The range'],
    ['p<0.05', 'p>0.05', 'p=1', 'p=0'],
];
$add = static function (string $type, ?string $which, array $record) use ($questions, $category, $quiz) {
    quiz_add_quiz_question($questions->create_question($type, $which, ['category' => $category->id] + $record)->id, $quiz);
};
foreach ($choices as $i => $answers) {
    $add('multichoice', 'one_of_four', ['name' => 'Choice ' . ($i + 1), 'fraction' => ['1.0', '0.0', '0.0', '0.0'],
        'answer' => array_map(static fn($answer) => ['text' => '<p>' . s($answer) . '</p>', 'format' => FORMAT_HTML], $answers),
        'feedback' => array_fill(0, 4, ['text' => '', 'format' => FORMAT_HTML])]);
}
$add('truefalse', 'true', ['name' => 'True or false']);
$add('description', null, ['name' => 'Text between the questions']);
$add('essay', 'plain', ['name' => 'Essay, not graded yet']);
\mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();

foreach ($learners as $i => $learner) {
    \core\session\manager::set_user($learner);
    $ability = 0.3 + 0.65 * $i / count($learners);
    $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $learner->id);
    $usage = question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
    $usage->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
    $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $learner->id);
    quiz_start_new_attempt($quizobj, $usage, $attempt, 1, time());
    quiz_attempt_save_started($quizobj, $usage, $attempt);
    $data = [];
    foreach ($usage->get_slots() as $slot) {
        $qa = $usage->get_question_attempt($slot);
        $question = $qa->get_question();
        $right = mt_rand(0, 999) / 1000 < $ability;
        $type = $question->get_type_name();
        if ($type === 'multichoice') {
            $ids = array_keys($question->answers);
            sort($ids);
            // Nobody takes the last option of the first question.
            $wanted = $right ? $ids[0] : $ids[mt_rand(1, $slot === 1 ? 2 : 3)];
            $data[$slot] = ['answer' => clean_param($question->answers[$wanted]->answer, PARAM_NOTAGS)];
        } else if ($type === 'truefalse') {
            $data[$slot] = ['answer' => (int)$right];
        } else if ($type === 'essay') {
            $data[$slot] = ['answer' => 'p<0.05', 'answerformat' => FORMAT_PLAIN];
        }
    }
    $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
    $attemptobj->process_submitted_actions(time(), false, $data);
    $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
    if (method_exists($attemptobj, 'process_submit')) {
        $attemptobj->process_submit(time(), false);
        $attemptobj->process_grade_submission(time());
    } else {
        $attemptobj->process_finish(time(), false);
    }
}
\core\session\manager::set_user(get_admin());

// Events of 35 days. Every tenth learner does nothing in the last week.
$names = [
    'page' => ['\mod_page\event\course_module_viewed', 'mod_page', 'r'],
    'quiz' => ['\mod_quiz\event\attempt_viewed', 'mod_quiz', 'r'],
    'assign' => ['\mod_assign\event\submission_created', 'mod_assign', 'c'],
    'forum' => ['\mod_forum\event\post_created', 'mod_forum', 'c'],
];
$today = intdiv(time(), DAYSECS) * DAYSECS;
$expected = 0;
$rows = [];
foreach ($learners as $i => $learner) {
    for ($day = 35; $day >= 1; $day--) {
        if ($i % 10 === 9 && $day <= 7) {
            continue;
        }
        for ($n = 0; $n < (int)$options['events'] + $day % 3; $n++) {
            $type = array_keys($names)[($i + $n) % 4];
            $rows[] = ['eventname' => $names[$type][0], 'component' => $names[$type][1],
                'crud' => $names[$type][2], 'edulevel' => 2,
                'priority' => 'highfreq', 'contextid' => context_module::instance($cms[$type])->id, 'courseid' => $course->id,
                'cmid' => $cms[$type], 'userid' => $learner->id, 'relateduserid' => 0, 'objectid' => 1, 'payload' => '{}',
                'status' => 'pending', 'retries' => 0, 'nextattempt' => 0, 'timesent' => 0,
                'timecreated' => $today - $day * DAYSECS + (7 + $n) * HOURSECS + $i];
            $expected++;
        }
    }
}
$DB->insert_records('local_aibridge_outbox', $rows);
\local_aibridge\observer\event_observer::flush();

$start = microtime(true);
do {
    $stats = \local_aibridge\streaming\dispatcher::run();
} while ($stats['aggregated'] + $stats['sent'] > 0);
$delivery = microtime(true) - $start;
$start = microtime(true);
$result = \local_aibridge\analytics\anomaly_detector::run_course((int)$course->id);
\local_aibridge\analytics\dashboard::invalidate();

cli_writeln(sprintf('%d events of the last weeks added up in %.1f s.', $expected, $delivery));
cli_writeln(sprintf('%d learners checked, %d alerts, %.1f s.', $result['learners'], $result['alerts'], microtime(true) - $start));
cli_writeln('Users: teacher' . $run . ', tutor' . $run . ' (Lab 1), nogroup' . $run . ', p1x' . $run . ' and so on.');
cli_writeln('Course: ' . (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false));
