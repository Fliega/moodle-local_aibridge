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
 * Institutional CoursePulse report: curriculum funnels and course activity for a category or the site.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_aibridge\analytics\curriculum_funnel;
use local_aibridge\analytics\nl_query_builder;
use local_aibridge\analytics\scope;

$contextid = optional_param('contextid', context_system::instance()->id, PARAM_INT);
$context = context::instance_by_id($contextid);
if (!($context instanceof context_coursecat) && !($context instanceof context_system)) {
    throw new moodle_exception('invalidcontext', 'error');
}
$url = new moodle_url('/local/aibridge/institution.php', ['contextid' => $context->id]);
if ($context instanceof context_system) {
    require_once($CFG->libdir . '/adminlib.php');
    admin_externalpage_setup('local_aibridge_institution', '', null, $url, ['pagelayout' => 'report']);
} else {
    require_login();
    require_capability('local/aibridge:viewinstitutionaldata', $context);
    $PAGE->set_url($url);
    $PAGE->set_context($context);
    $PAGE->set_pagelayout('report');
    $PAGE->set_title(get_string('institution', 'local_aibridge'));
    $PAGE->set_heading($context->get_context_name(false));
}

$courseids = scope::courses($context);

// Funnels from the setting, one per line: "Name: SHORT-1, SHORT-2, SHORT-3". Only courses in scope count.
$funnels = [];
foreach (\local_aibridge\local\config::lines('funnels') as $line) {
    [$name, $list] = array_pad(explode(':', $line, 2), 2, '');
    $shortnames = array_filter(array_map('trim', explode(',', $list)));
    if (!$shortnames) {
        continue;
    }
    [$insql, $params] = $DB->get_in_or_equal($shortnames);
    $found = $DB->get_records_select_menu('course', "shortname $insql", $params, '', 'shortname, id');
    $ids = [];
    foreach ($shortnames as $shortname) {
        if (isset($found[$shortname]) && in_array((int)$found[$shortname], $courseids, true)) {
            $ids[] = (int)$found[$shortname];
        }
    }
    if (count($ids) >= 2) {
        $steps = curriculum_funnel::build($ids);
        // A later course can have more learners than the first one.
        $first = max(1, ...array_map(static fn($step) => (int)$step['started'], $steps));
        foreach ($steps as $i => &$step) {
            // The bar of those who passed lies inside the bar of those who started.
            $step['width'] = $step['passed'] ? max(4, (int)round($step['passed'] * 100 / max(1, (int)$step['started']))) : 0;
            $step['startedwidth'] = $step['started'] ? max(4, (int)round($step['started'] * 100 / $first)) : 0;
            $step['passratelabel'] = $step['passrate'] === null ? '–' : round($step['passrate'] * 100) . ' %';
            $step['continuationlabel'] = $step['continuation'] === null ? '' : round($step['continuation'] * 100) . ' %';
            $step['hascontinuation'] = $i > 0;
            $step['startedlabel'] = $step['started'] ?? '< k';
            $step['passedlabel'] = $step['passed'] ?? '< k';
        }
        unset($step);
        $funnels[] = ['name' => format_string(trim($name), true, ['escape' => false]), 'steps' => $steps];
    }
}

$checked = nl_query_builder::validate(['metric' => 'active_learners', 'groupby' => 'course', 'window' => ['days' => 28],
    'limit' => 50]);
$courses = nl_query_builder::run($checked['spec'], $courseids)['rows'];

\local_aibridge\event\institution_viewed::fire($context->id, 0, ['view' => 'overview']);
$PAGE->requires->js_call_amd('local_aibridge/institution', 'init', [(int)$context->id]);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_aibridge/institution', [
    'contextid' => (int)$context->id,
    'hasfunnels' => !empty($funnels),
    'funnels' => $funnels,
    'hascourses' => !empty($courses),
    'courses' => array_map(static fn($r) => ['label' => $r['label'], 'value' => (int)$r['value']], $courses),
    'canai' => \local_aibridge\local\config::bool('aienabled') && has_capability('local/aibridge:useai', $context),
    'mink' => \local_aibridge\local\config::int('mink'),
    'settingsurl' => has_capability('moodle/site:config', context_system::instance())
        ? (new moodle_url('/admin/settings.php', ['section' => 'local_aibridge_analytics']))->out(false) : null,
]);
echo $OUTPUT->footer();
