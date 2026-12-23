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
 * "Ask your data": a question in plain language becomes a validated query spec.
 *
 * The spec is shown next to the answer, so the user sees exactly what was counted.
 *
 * @module     local_aibridge/nl_analytics
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */


import Notification from 'core/notification';
import Pending from 'core/pending';
import {el, empty, fill, num, percent, call, strings} from 'local_aibridge/util';

const KEYS = ['answer', 'value', 'change', 'previous', 'querythatran', 'nlnorows', 'groupssuppressed', 'nlinvalid', 'working',
    'aidisclosureshort', 'group'];

/**
 * Wires a question form.
 *
 * @param {HTMLFormElement} form
 * @param {HTMLElement} output
 * @param {number} contextid Course or category context.
 */
export const init = async(form, output, contextid) => {
    const str = await strings(KEYS);
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const question = form.elements.question.value.trim();
        if (!question) {
            form.elements.question.focus();
            return;
        }
        const pending = new Pending('local_aibridge/nl');
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        output.replaceChildren(empty(str.working));
        call('local_aibridge_nl_query', {contextid, question})
            .then((result) => {
                show(output, result, str);
                return;
            })
            .catch(Notification.exception)
            .finally(() => {
                button.disabled = false;
                pending.resolve();
            });
    });
};

/**
 * Shows the result.
 *
 * @param {HTMLElement} output
 * @param {Object} result
 * @param {Object} str
 */
const show = (output, result, str) => {
    const spec = el('details', {'class': 'small mt-2'}, [
        el('summary', {text: str.querythatran}),
        el('pre', {'class': 'mb-0 p-2 bg-body-tertiary rounded', text: JSON.stringify(JSON.parse(result.spec || '{}'), null, 2)}),
    ]);
    if (result.errors && result.errors.length) {
        output.replaceChildren(el('div', {'class': 'alert alert-warning', text: str.nlinvalid + ' ' + result.errors.join(', ')}),
            spec);
        return;
    }
    const rows = JSON.parse(result.rows || '[]');
    const parsed = JSON.parse(result.spec || '{}');
    if (!rows.length) {
        output.replaceChildren(empty(str.nlnorows), spec);
        return;
    }
    const compare = parsed.compare === 'previous_window';
    const head = [str.group, str.value].concat(compare ? [str.previous, str.change] : []);
    const table = el('table', {'class': 'table table-sm mb-0'}, [
        el('thead', {}, [el('tr', {}, head.map((h, i) => el('th', {scope: 'col', 'class': i ? 'text-end' : '', text: h})))]),
        el('tbody', {}, rows.map((row) => el('tr', {}, [
            el('td', {text: row.label}),
            el('td', {'class': 'text-end', text: num(row.value, 1)}),
        ].concat(compare ? [
            el('td', {'class': 'text-end', text: num(row.previous, 1)}),
            el('td', {'class': 'text-end' + (row.change < 0 ? ' text-danger' : ''), text: percent(row.change)}),
        ] : [])))),
    ]);
    const children = [el('div', {'class': 'table-responsive'}, [table])];
    if (result.suppressed) {
        const text = fill(str.groupssuppressed, result.suppressed);
        children.push(el('p', {'class': 'small text-body-secondary mt-1 mb-0', text}));
    }
    children.push(el('p', {'class': 'small text-body-secondary mt-1 mb-0', text: str.aidisclosureshort}), spec);
    output.replaceChildren(...children);
};
