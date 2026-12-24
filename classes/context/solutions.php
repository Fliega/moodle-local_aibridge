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

namespace local_aibridge\context;

/**
 * Collects the answers a tutor must not give away.
 *
 * Only lessons store right answers of their own: quizzes have no tutor, and the other activities the tutor covers hold
 * no answer key. The texts never go to the model. They are compared with its reply.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class solutions {
    /** @var int Most answers compared with one reply. */
    private const MAX_ANSWERS = 500;

    /**
     * Right answers of an activity that the learner has not found yet, as plain text.
     *
     * @param \cm_info $cm
     * @param int $userid Learner who asks the tutor.
     * @return string[]
     */
    public static function from_cm(\cm_info $cm, int $userid): array {
        return $cm->modname === 'lesson' ? self::lesson($cm, $userid) : [];
    }

    /**
     * Right answers of short answer, multiple choice and numerical questions in a lesson.
     *
     * "True" and "false" say nothing without their question, and matching questions consist of pairs, so both are left out.
     * An answer in the name of the lesson is no secret, and comparing it would block nearly every reply.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return string[]
     */
    private static function lesson(\cm_info $cm, int $userid): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        foreach (['shortanswer', 'multichoice', 'numerical'] as $type) {
            require_once($CFG->dirroot . '/mod/lesson/pagetypes/' . $type . '.php');
        }
        $lesson = new \lesson($DB->get_record('lesson', ['id' => $cm->instance], '*', MUST_EXIST), $cm, $cm->get_course());
        $types = [LESSON_PAGE_SHORTANSWER, LESSON_PAGE_MULTICHOICE, LESSON_PAGE_NUMERICAL];
        [$insql, $params] = $DB->get_in_or_equal($types, SQL_PARAMS_NAMED);
        $sql = "SELECT a.id, a.pageid, a.jumpto, a.score, a.answer, p.qtype, p.qoption
                  FROM {lesson_answers} a
                  JOIN {lesson_pages} p ON p.id = a.pageid
                 WHERE p.lessonid = :lessonid AND p.qtype {$insql}
                       AND NOT EXISTS (SELECT 1
                                         FROM {lesson_attempts} t
                                        WHERE t.pageid = p.id AND t.userid = :userid AND t.correct = 1)
              ORDER BY a.id";
        $name = \core_text::strtolower($cm->get_formatted_name());
        $answers = [];
        foreach ($DB->get_records_sql($sql, $params + ['lessonid' => $cm->instance, 'userid' => $userid]) as $row) {
            $correct = $lesson->custom ? $row->score > 0 : $lesson->jumpto_is_correct($row->pageid, $row->jumpto);
            if (!$correct) {
                continue;
            }
            $text = extractor::html_to_text((string)$row->answer);
            if ((int)$row->qtype === (int)LESSON_PAGE_SHORTANSWER && ($row->qoption || str_contains($text, '*'))) {
                // A pattern stands for many answers and never appears in a reply as it is.
                continue;
            }
            if ($text !== '' && !str_contains($name, \core_text::strtolower($text))) {
                $answers[$text] = $text;
            }
        }
        return array_slice(array_values($answers), 0, self::MAX_ANSWERS);
    }
}
