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

use local_aibridge\local\plain;

/**
 * Turns course activities into plain source text for prompts.
 *
 * Supported: page, book, label, lesson pages, resource files (PDF, text, HTML), forum discussions and
 * assignments with their rubric. Every extractor respects what the current user may see, so a teacher
 * cannot feed a hidden forum of another group into a prompt by accident, and a learner's tutor does not know more
 * than the learner's own pages show.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class extractor {
    /** @var int Upper limit of extracted characters per activity. */
    public const MAX_CHARS = 60000;

    /** @var int Forum posts read per extraction, newest discussions first. */
    public const MAX_POSTS = 200;

    /** @var string[] Module names with an extractor. */
    public const SUPPORTED = ['page', 'book', 'label', 'lesson', 'resource', 'forum', 'assign'];

    /** @var string[] Module names whose text depends on who asks, so answers based on it are not shared. */
    public const PERSONAL = ['lesson', 'assign'];

    /**
     * Source text of an activity.
     *
     * @param \cm_info $cm
     * @return string
     * @throws \moodle_exception When the activity is not visible to the user or has no extractor.
     */
    public static function from_cm(\cm_info $cm): string {
        if (!$cm->uservisible) {
            throw new \moodle_exception('errornotvisible', 'local_aibridge');
        }
        if (!in_array($cm->modname, self::SUPPORTED, true)) {
            throw new \moodle_exception('errornoextractor', 'local_aibridge', '', $cm->modname);
        }
        $context = \context_module::instance($cm->id);
        $text = match ($cm->modname) {
            'page' => self::page($cm, $context),
            'book' => self::book($cm, $context),
            'label' => self::html_to_text((string)$cm->get_formatted_content()),
            'lesson' => self::lesson($cm, $context),
            'resource' => self::resource($context),
            'forum' => self::forum($cm, $context),
            'assign' => self::assign($cm, $context),
        };
        return \core_text::substr(trim($text), 0, self::MAX_CHARS);
    }

    /**
     * Plain text from HTML, keeping paragraph breaks.
     *
     * @param string $html
     * @return string
     */
    public static function html_to_text(string $html): string {
        $html = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', '', $html);
        $html = preg_replace('~<(br|/p|/div|/li|/h[1-6]|/tr)\s*/?>~i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        return trim(preg_replace("/\n\s*\n+/", "\n\n", $text));
    }

    /**
     * Formatted intro of an activity.
     *
     * @param \stdClass $record Activity record with intro and introformat.
     * @param \context $context
     * @return string
     */
    private static function intro(\stdClass $record, \context $context): string {
        return isset($record->intro) ? self::html_to_text(format_text(
            (string)$record->intro,
            (int)$record->introformat,
            ['context' => $context, 'noclean' => false]
        )) : '';
    }

    /**
     * Page.
     *
     * @param \cm_info $cm
     * @param \context_module $context
     * @return string
     */
    private static function page(\cm_info $cm, \context_module $context): string {
        global $DB;
        $page = $DB->get_record(
            'page',
            ['id' => $cm->instance],
            'id, name, intro, introformat, content, contentformat',
            MUST_EXIST
        );
        $content = file_rewrite_pluginfile_urls(
            (string)$page->content,
            'pluginfile.php',
            $context->id,
            'mod_page',
            'content',
            0
        );
        return format_string($page->name, true, ['context' => $context]) . "\n\n" .
            self::html_to_text(format_text($content, (int)$page->contentformat, ['context' => $context]));
    }

    /**
     * Book: visible chapters in order.
     *
     * @param \cm_info $cm
     * @param \context_module $context
     * @return string
     */
    private static function book(\cm_info $cm, \context_module $context): string {
        global $DB;
        $out = [];
        $chapters = $DB->get_records(
            'book_chapters',
            ['bookid' => $cm->instance, 'hidden' => 0],
            'pagenum',
            'id, title, content, contentformat'
        );
        foreach ($chapters as $chapter) {
            $out[] = format_string($chapter->title, true, ['context' => $context]) . "\n" .
                self::html_to_text(format_text((string)$chapter->content, (int)$chapter->contentformat, ['context' => $context]));
        }
        return implode("\n\n", $out);
    }

    /**
     * Lesson: content pages and question pages, without answers. Learners get the pages they have completed.
     *
     * @param \cm_info $cm
     * @param \context_module $context
     * @return string
     */
    private static function lesson(\cm_info $cm, \context_module $context): string {
        global $DB;
        $out = [];
        $seen = has_any_capability(['mod/lesson:manage', 'mod/lesson:grade'], $context) ? null : self::lesson_pages_seen($cm);
        $pages = $DB->get_records('lesson_pages', ['lessonid' => $cm->instance], 'id', 'id, title, contents, contentsformat');
        foreach ($pages as $page) {
            if ($seen !== null && !isset($seen[(int)$page->id])) {
                continue;
            }
            $out[] = format_string($page->title, true, ['context' => $context]) . "\n" .
                self::html_to_text(format_text((string)$page->contents, (int)$page->contentsformat, ['context' => $context]));
        }
        return implode("\n\n", $out);
    }

    /**
     * Lesson pages the current user has completed, none while the lesson is closed or locked by a password.
     *
     * @param \cm_info $cm
     * @return array<int, bool> Page ids as keys.
     */
    private static function lesson_pages_seen(\cm_info $cm): array {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        $lesson = new \lesson($DB->get_record('lesson', ['id' => $cm->instance], '*', MUST_EXIST), $cm, $cm->get_course());
        $lesson->update_effective_access($USER->id);
        if ($lesson->get_time_restriction_status() || $lesson->get_password_restriction_status('')) {
            return [];
        }
        $seen = [];
        foreach (['lesson_branch', 'lesson_attempts'] as $table) {
            $pages = $DB->get_fieldset_select($table, 'pageid', 'lessonid = ? AND userid = ?', [$cm->instance, $USER->id]);
            $seen += array_fill_keys(array_map('intval', $pages), true);
        }
        return $seen;
    }

    /**
     * File resource: PDF, plain text or HTML.
     *
     * @param \context_module $context
     * @return string
     */
    private static function resource(\context_module $context): string {
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'mod_resource', 'content', 0, 'sortorder DESC, id ASC', false);
        $file = reset($files);
        if (!$file) {
            return '';
        }
        $mime = $file->get_mimetype();
        if ($file->get_filesize() > 50 * 1024 * 1024) {
            throw new \moodle_exception('errorfiletoolarge', 'local_aibridge');
        }
        return match (true) {
            $mime === 'application/pdf' => pdf_text::extract($file->get_content()),
            str_starts_with($mime, 'text/html') => self::html_to_text(self::utf8($file->get_content())),
            str_starts_with($mime, 'text/') => self::utf8($file->get_content()),
            default => throw new \moodle_exception('errorfiletype', 'local_aibridge', '', s($mime)),
        };
    }

    /**
     * Text files of older programs are often not UTF-8, which no request to a model can carry.
     *
     * @param string $text
     * @return string
     */
    private static function utf8(string $text): string {
        return preg_match('//u', $text) ? $text : \core_text::convert($text, 'windows-1252', 'UTF-8');
    }

    /**
     * Forum: discussions the user can see, with their posts, newest discussions first.
     *
     * @param \cm_info $cm
     * @param \context_module $context
     * @return string
     */
    private static function forum(\cm_info $cm, \context_module $context): string {
        global $CFG, $DB, $USER;
        $forum = $DB->get_record('forum', ['id' => $cm->instance], 'id, type, intro, introformat', MUST_EXIST);
        if (!has_capability('mod/forum:viewdiscussion', $context)) {
            return self::intro($forum, $context);
        }
        $params = ['forum' => $cm->instance, 'me' => $USER->id, 'now1' => time(), 'now2' => time()];
        $where = 'd.forum = :forum AND (p.privatereplyto = 0 OR p.privatereplyto = :me OR p.userid = :me2)';
        $params['me2'] = $USER->id;
        if (!has_capability('mod/forum:viewhiddentimedposts', $context)) {
            $where .= ' AND (d.timestart = 0 OR d.timestart <= :now1) AND (d.timeend = 0 OR d.timeend > :now2)';
        }
        if (has_capability('mod/forum:readprivatereplies', $context)) {
            $where = str_replace('(p.privatereplyto = 0 OR p.privatereplyto = :me OR p.userid = :me2)', '1 = 1', $where);
            unset($params['me'], $params['me2']);
        }
        // Question and answer forums show the answers of others only to people who have answered some time ago.
        if ($forum->type === 'qanda' && !has_capability('mod/forum:viewqandawithoutposting', $context)) {
            $where .= ' AND (p.parent = 0 OR p.userid = :me3 OR d.userid = :me4 OR EXISTS (
                            SELECT 1 FROM {forum_posts} own
                             WHERE own.discussion = d.id AND own.userid = :me5 AND own.created <= :answered))';
            $params += ['me3' => $USER->id, 'me4' => $USER->id, 'me5' => $USER->id,
                'answered' => time() - (int)$CFG->maxeditingtime];
        }
        // Separate groups: only the discussions of the user's groups and those for all participants.
        if (groups_get_activity_groupmode($cm) == SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context)) {
            $groups = array_keys(groups_get_all_groups($cm->course, $USER->id, $cm->groupingid, 'g.id', false, true));
            [$insql, $inparams] = $DB->get_in_or_equal(array_merge([-1], $groups), SQL_PARAMS_NAMED, 'grp');
            $where .= " AND d.groupid $insql";
            $params += $inparams;
        }
        $sql = "SELECT p.id, p.subject, p.message, p.messageformat
                  FROM {forum_posts} p
                  JOIN {forum_discussions} d ON d.id = p.discussion
                 WHERE $where
              ORDER BY d.timemodified DESC, p.created ASC";
        $out = [];
        // Authors stay out: names would only be scrubbed again, and the content is what matters.
        foreach ($DB->get_records_sql($sql, $params, 0, self::MAX_POSTS) as $post) {
            $out[] = '- ' . format_string($post->subject, true, ['context' => $context]) . ': ' .
                self::html_to_text(format_text((string)$post->message, (int)$post->messageformat, ['context' => $context]));
        }
        return self::intro($forum, $context) . "\n\n" . implode("\n", $out);
    }

    /**
     * Assignment: brief and, when defined, its rubric. Learners get what the assignment page shows them.
     *
     * @param \cm_info $cm
     * @param \context_module $context
     * @return string
     */
    private static function assign(\cm_info $cm, \context_module $context): string {
        global $CFG, $DB, $USER;
        $assign = $DB->get_record(
            'assign',
            ['id' => $cm->instance],
            'id, name, intro, introformat, activity, activityformat',
            MUST_EXIST
        );
        $text = format_string($assign->name, true, ['context' => $context]);
        $staff = has_any_capability(['mod/assign:grade', 'moodle/course:manageactivities'], $context);
        $showintro = $showactivity = $staff;
        if (!$staff) {
            require_once($CFG->dirroot . '/mod/assign/locallib.php');
            $instance = new \assign($context, $cm, $cm->get_course());
            $showactivity = $instance->submissions_open($USER->id, true) || $instance->get_user_submission($USER->id, false);
            $showintro = $instance->show_intro();
        }
        if ($showintro) {
            $text .= "\n\n" . self::intro($assign, $context);
        }
        if ($showactivity && !empty($assign->activity)) {
            $text .= "\n\n" . self::html_to_text(format_text(
                (string)$assign->activity,
                (int)$assign->activityformat,
                ['context' => $context]
            ));
        }
        $rubric = self::rubric($context, $staff);
        return $rubric ? $text . "\n\nRubric:\n" . $rubric : $text;
    }

    /**
     * Rubric of an activity as text, or empty.
     *
     * @param \context_module $context
     * @param bool $staff Learners only get a rubric that is ready and shown before grading.
     * @return string
     */
    private static function rubric(\context_module $context, bool $staff): string {
        global $DB;
        if (!$staff) {
            $definition = $DB->get_record_sql("SELECT d.id, d.status, d.options
                                                 FROM {grading_areas} a
                                                 JOIN {grading_definitions} d ON d.areaid = a.id AND d.method = 'rubric'
                                                WHERE a.contextid = ? AND a.areaname = 'submissions'", [$context->id]);
            $options = $definition ? (json_decode((string)$definition->options, true) ?: []) : [];
            // 20 is gradingform_controller::DEFINITION_STATUS_READY.
            if (!$definition || (int)$definition->status !== 20 || empty($options['alwaysshowdefinition'] ?? 1)) {
                return '';
            }
        }
        $sql = "SELECT c.id AS criterionid, c.description, c.sortorder, l.definition, l.score
                  FROM {grading_areas} a
                  JOIN {grading_definitions} d ON d.areaid = a.id AND d.method = 'rubric'
                  JOIN {gradingform_rubric_criteria} c ON c.definitionid = d.id
                  JOIN {gradingform_rubric_levels} l ON l.criterionid = c.id
                 WHERE a.contextid = ? AND a.activemethod = 'rubric'
              ORDER BY c.sortorder, l.score";
        $lines = [];
        $rs = $DB->get_recordset_sql($sql, [$context->id]);
        foreach ($rs as $row) {
            $key = (int)$row->criterionid;
            $lines[$key] ??= '- ' . plain::strip((string)$row->description) . ':';
            $lines[$key] .= ' [' . (float)$row->score . '] ' . plain::strip((string)$row->definition) . ';';
        }
        $rs->close();
        return implode("\n", $lines);
    }
}
