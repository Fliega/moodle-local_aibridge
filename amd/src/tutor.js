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
 * Learner tutor panel on activity pages.
 *
 * @module     local_aibridge/tutor
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {callAi, showError} from 'local_aibridge/policy';
import {el, strings} from 'local_aibridge/util';

/**
 * Wires the panel.
 *
 * @param {number} cmid
 */
export const init = async(cmid) => {
    const root = document.querySelector(`[data-region="local-aibridge-tutor"][data-cmid="${cmid}"]`);
    if (!root) {
        return;
    }
    document.getElementById('page')?.append(el('div', {'class': 'local-aibridge-end d-print-none', 'aria-hidden': 'true'}));
    const str = await strings(['you', 'tutor', 'thinking']);
    const toggle = root.querySelector('[data-action="toggle-tutor"]');
    const panel = root.querySelector('.local-aibridge-tutor-panel');
    const form = root.querySelector('[data-region="form"]');
    const log = root.querySelector('[data-region="log"]');

    toggle.addEventListener('click', () => {
        panel.hidden = !panel.hidden;
        toggle.setAttribute('aria-expanded', String(!panel.hidden));
        if (!panel.hidden) {
            form.elements.question.focus();
        }
    });
    panel.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            toggle.focus();
        }
    });
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const question = form.elements.question.value.trim();
        if (!question) {
            return;
        }
        form.querySelector('button[type="submit"]').disabled = true;
        const asked = el('p', {'class': 'mb-1'}, [el('strong', {text: str.you + ': '}), question]);
        const waiting = el('p', {'class': 'mb-1 text-body-secondary', text: str.thinking});
        log.append(asked, waiting);
        form.elements.question.value = '';
        callAi('local_aibridge_ask_tutor', {cmid, question, mode: form.elements.hint.checked ? 'hint_only' : 'socratic_tutor'})
            .then((result) => {
                waiting.replaceWith(el('div', {'class': 'mb-2'}, [
                    el('p', {'class': 'mb-0'}, [el('strong', {text: str.tutor + ': '}), result.answer]),
                    el('p', {'class': 'small text-body-secondary mb-0', text: result.disclosure}),
                ]));
                return;
            })
            .catch((err) => {
                // The question goes back into its field, unless the next one is already there.
                asked.remove();
                waiting.remove();
                form.elements.question.value = form.elements.question.value || question;
                showError(err);
            })
            .finally(() => {
                form.querySelector('button[type="submit"]').disabled = false;
                log.scrollTop = log.scrollHeight;
            });
    });
};
