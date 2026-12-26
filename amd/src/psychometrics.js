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
 * Quiz psychometrics table with AI repair of weak distractors.
 *
 * @module     local_aibridge/psychometrics
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Pending from 'core/pending';
import {add as addToast} from 'core/toast';
import Config from 'core/config';
import {el, empty, fill, percent, num} from 'local_aibridge/util';
import {wait} from 'local_aibridge/job';
import {callAi, showError} from 'local_aibridge/policy';

/**
 * Renders the quiz chooser and the table.
 *
 * @param {HTMLElement} region
 * @param {HTMLElement} selectregion
 * @param {Object} data {quizzes, quizid, cmid, stats}
 * @param {Object} str
 * @param {Object} opts {courseid, cangenerate, onquiz}
 */
export const render = (region, selectregion, data, str, opts) => {
    selectregion.replaceChildren();
    if (!data.quizzes || !data.quizzes.length) {
        region.replaceChildren(empty(str.noquizzes));
        return;
    }
    const select = el('select', {'class': 'form-select', 'aria-label': str.quiz},
        data.quizzes.map((q) => el('option', {value: q.quizid, selected: q.selected, text: q.name})));
    select.addEventListener('change', () => opts.onquiz(parseInt(select.value, 10)));
    selectregion.append(select);

    const stats = data.stats || {};
    if (stats.toofew) {
        region.replaceChildren(empty(fill(str.toofewattempts, stats.attempts)));
        return;
    }
    const facts = el('dl', {'class': 'row small mb-2'}, [
        el('dt', {'class': 'col-auto', text: str.attempts}), el('dd', {'class': 'col-auto', text: num(stats.attempts)}),
        el('dt', {'class': 'col-auto', text: str.alpha}), el('dd', {'class': 'col-auto', text: num(stats.alpha, 2)}),
        el('dt', {'class': 'col-auto', text: str.sem}), el('dd', {'class': 'col-auto', text: num(stats.sem, 2)}),
    ]);
    const rows = [];
    (stats.items || []).forEach((item) => {
        const weak = (item.distractors || []).filter((d) => d.weak);
        const action = el('td', {'class': 'text-end'});
        if (opts.cangenerate && weak.length) {
            const button = el('button', {type: 'button', 'class': 'btn btn-sm btn-outline-primary', text: str.repairdistractors});
            button.addEventListener('click', () => repair(button, item, weak, data.cmid, str, opts));
            action.append(button);
        }
        rows.push(el('tr', {}, [
            el('td', {text: String(item.slot)}),
            el('td', {text: item.name || ''}),
            el('td', {'class': 'text-end', text: percent(item.facility)}),
            el('td', {'class': 'text-end', text: num(item.discrimination, 2)}),
            el('td', {'class': 'text-end', text: item.distractorefficiency === null ? '–' : percent(item.distractorefficiency)}),
            el('td', {}, item.flag ? [el('span', {'class': 'badge text-bg-warning', text: str.review})] : []),
            action,
        ]));
        rows.push(el('tr', {hidden: true, 'data-region': 'proposals-' + item.slot}, [el('td', {colspan: 7})]));
    });
    const table = el('table', {'class': 'table table-sm align-middle'}, [
        el('thead', {}, [el('tr', {}, [str.slot, str.question, str.facility, str.discrimination, str.distractorefficiency, '', '']
            .map((label, i) => el('th', {scope: 'col', 'class': i >= 2 && i <= 4 ? 'text-end' : '', text: label})))]),
        el('tbody', {}, rows),
    ]);
    region.replaceChildren(facts, stats.ungraded ? el('p', {'class': 'small text-body-secondary',
        text: fill(str.ungradedquestions, stats.ungraded)}) : '', el('div', {'class': 'table-responsive'}, [table]));
};

/**
 * Asks the model for better distractors and shows them under the question.
 *
 * @param {HTMLElement} button
 * @param {Object} item
 * @param {Array} weak
 * @param {number} cmid
 * @param {Object} str
 * @param {Object} opts
 */
const repair = (button, item, weak, cmid, str, opts) => {
    const pending = new Pending('local_aibridge/repair');
    button.disabled = true;
    button.textContent = str.working;
    const row = button.closest('table').querySelector(`[data-region="proposals-${item.slot}"]`);
    callAi('local_aibridge_generate_content', {courseid: opts.courseid, purpose: 'distractors', questionid: item.questionid,
        weak: weak.map((d) => d.answerid)})
    .then(({jobid}) => wait(jobid))
    .then((result) => {
        const cell = row.firstElementChild;
        const list = el('ul', {'class': 'mb-2'}, (result.distractors || []).map((d) => el('li', {}, [
            el('del', {'class': 'text-body-secondary me-2', text: d.replaces}),
            el('strong', {text: d.text}),
            d.rationale ? el('div', {'class': 'small text-body-secondary', text: d.rationale}) : '',
        ])));
        const edit = new URL(Config.wwwroot + '/question/bank/editquestion/question.php');
        edit.searchParams.set('id', item.questionid);
        edit.searchParams.set('cmid', cmid);
        cell.replaceChildren(
            el('p', {'class': 'small mb-1', text: str.proposals}), list,
            el('p', {'class': 'small text-body-secondary mb-1', text: str.aireview}),
            el('a', {'class': 'btn btn-sm btn-primary', href: edit.toString(), text: str.editquestion}));
        row.hidden = false;
        addToast(fill(str.proposalsready, (result.distractors || []).length));
        return;
    })
    .catch(showError)
    .finally(() => {
        button.disabled = false;
        button.textContent = str.repairdistractors;
        pending.resolve();
    });
};
