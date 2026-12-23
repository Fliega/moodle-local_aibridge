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

namespace local_aibridge\hook;

use local_aibridge\local\config;

/**
 * Output hooks: the learner tutor panel on activity pages.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class output {
    /** @var string[] Activities the tutor appears on. Quizzes never: the tutor must not become an exam aid. */
    public const TUTOR_MODULES = ['page', 'book', 'lesson', 'resource', 'assign', 'label'];

    /**
     * Adds the tutor button to activity pages when enabled and allowed.
     *
     * @param \core\hook\output\before_footer_html_generation $hook
     * @return void
     */
    public static function before_footer(\core\hook\output\before_footer_html_generation $hook): void {
        global $PAGE, $OUTPUT;
        if (
            during_initial_install() || !config::bool('aienabled') || !config::bool('tutorenabled') || !$PAGE->cm
                || !in_array($PAGE->cm->modname, self::TUTOR_MODULES, true) || $PAGE->pagelayout === 'embedded'
        ) {
            return;
        }
        $context = \context_module::instance($PAGE->cm->id);
        if (!has_capability('local/aibridge:useai', $context)) {
            return;
        }
        $hook->add_html($OUTPUT->render_from_template('local_aibridge/tutor_panel', ['cmid' => (int)$PAGE->cm->id,
            'uniqid' => \html_writer::random_id('aibtutor')]));
        $PAGE->requires->js_call_amd('local_aibridge/tutor', 'init', [(int)$PAGE->cm->id]);
    }
}
