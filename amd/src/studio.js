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
 * AI studio: queues a draft, waits for it and puts it into an editable box.
 *
 * @module     local_aibridge/studio
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import Pending from 'core/pending';
import {add as addToast} from 'core/toast';
import {el, empty, fill, call, strings} from 'local_aibridge/util';
import {wait} from 'local_aibridge/job';

const KEYS = ['queued', 'running', 'draftready', 'questionsfound', 'problemsfound', 'criteriafound', 'copied', 'repairednote',
    'cachednote', 'redactednote', 'nosource'];

/**
 * Starts the studio.
 *
 * @param {number} courseid
 */
export const init = async(courseid) => {
    const root = document.querySelector(`[data-region="local-aibridge-studio"][data-courseid="${courseid}"]`);
    if (!root) {
        return;
    }
    const str = await strings(KEYS);
    const request = root.querySelector('[data-region="request"]');
    const save = root.querySelector('[data-region="save"]');
    const status = root.querySelector('[data-region="status"]');
    const preview = root.querySelector('[data-region="preview"]');
    const draft = save.elements.text;

    const purpose = () => request.querySelector('input[name="purpose"]:checked').value;
    request.addEventListener('change', () => {
        root.querySelector('[data-region="countfield"]').hidden = !['quiz_xml', 'gift'].includes(purpose());
    });

    request.addEventListener('submit', (e) => {
        e.preventDefault();
        const args = {courseid, purpose: purpose(), cmid: parseInt(request.elements.cmid.value, 10),
            text: request.elements.text.value, topic: request.elements.topic.value,
            count: parseInt(request.elements.count.value, 10) || 5};
        if (!args.cmid && args.text.trim() === '') {
            status.replaceChildren(el('div', {'class': 'alert alert-warning mb-0', text: str.nosource}));
            request.elements.text.focus();
            return;
        }
        const pending = new Pending('local_aibridge/studio');
        const button = request.querySelector('button[type="submit"]');
        button.disabled = true;
        save.hidden = true;
        status.replaceChildren(spinner(str.queued));
        // Only the request counts as pending: the draft itself comes from a background task.
        call('local_aibridge_generate_content', args)
            .finally(() => pending.resolve())
            .then(({jobid}) => {
                save.elements.jobid.value = jobid;
                return wait(jobid, (state) => status.replaceChildren(spinner(str[state] || str.running)));
            })
            .then((result) => {
                show(args.purpose, result);
                addToast(str.draftready);
                return;
            })
            .catch((err) => {
                status.replaceChildren();
                Notification.exception(err);
            })
            .finally(() => {
                button.disabled = false;
            });
    });

    save.addEventListener('click', (e) => {
        const action = e.target.closest('[data-action]')?.dataset.action;
        if (action === 'import' || action === 'rubric') {
            save.elements.action.value = action;
        } else if (action === 'copy') {
            window.navigator.clipboard.writeText(draft.value).then(() => addToast(str.copied)).catch(Notification.exception);
        }
    });

    /**
     * Shows a finished draft.
     *
     * @param {string} kind
     * @param {Object} result
     */
    const show = (kind, result) => {
        const notes = [];
        if (result.repaired) {
            notes.push(str.repairednote);
        }
        if (result.cached) {
            notes.push(str.cachednote);
        }
        if (result.redactions) {
            notes.push(fill(str.redactednote, result.redactions));
        }
        const isquiz = kind === 'quiz_xml' || kind === 'gift';
        const isrubric = kind === 'rubric';
        save.elements.format.value = kind === 'gift' ? 'gift' : 'xml';
        save.querySelector('[data-region="rubrictarget"]').hidden = !isrubric;
        const importbutton = save.querySelector('[data-action="import"]');
        if (importbutton) {
            importbutton.hidden = !isquiz;
        }
        const rubricbutton = save.querySelector('[data-action="rubric"]');
        if (rubricbutton) {
            rubricbutton.hidden = !isrubric;
        }
        preview.replaceChildren();
        if (isquiz) {
            draft.value = kind === 'gift' ? result.gift : result.xml;
            preview.append(el('p', {'class': 'mb-1', text: fill(str.questionsfound, (result.questions || []).length)}),
                el('ol', {'class': 'small'}, (result.questions || []).map((q) => el('li', {text: q.name}))));
        } else if (isrubric) {
            draft.value = JSON.stringify({criteria: result.criteria || []}, null, 2);
            preview.append(el('p', {'class': 'mb-1', text: fill(str.criteriafound, (result.criteria || []).length)}),
                el('ul', {'class': 'small'}, (result.criteria || []).map((c) => el('li', {text: c.description}))));
        } else {
            draft.value = result.summary || '';
        }
        if (result.errors && result.errors.length) {
            preview.append(el('div', {'class': 'alert alert-warning small', text: fill(str.problemsfound, result.errors.length) +
                ' ' + result.errors.join('; ')}));
        }
        status.replaceChildren(notes.length ? el('p', {'class': 'small text-body-secondary', text: notes.join(' ')}) : empty(''));
        save.hidden = false;
        draft.focus();
    };
};

/**
 * Spinner with a label.
 *
 * @param {string} label
 * @returns {HTMLElement}
 */
const spinner = (label) => el('div', {'class': 'd-flex align-items-center gap-2'}, [
    el('div', {'class': 'spinner-border spinner-border-sm', role: 'status', 'aria-hidden': 'true'}),
    el('span', {text: label}),
]);
