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
 * Engagement alerts and the drawer where a teacher reviews and sends a check-in message.
 *
 * The AI only drafts. Nothing is sent until the teacher presses Send, and the text they send is the text
 * in the box, edited or not.
 *
 * @module     local_aibridge/nudge_drawer
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Pending from 'core/pending';
import {add as addToast} from 'core/toast';
import {call, tell} from 'local_aibridge/request';
import {el, empty, fill, num} from 'local_aibridge/util';
import {wait} from 'local_aibridge/job';
import {callAi, showError} from 'local_aibridge/policy';

/**
 * Renders the alert list.
 *
 * @param {HTMLElement} root Dashboard root.
 * @param {Object} data {items}
 * @param {Object} str
 * @param {Object} opts {canai, onchange}
 */
export const render = (root, data, str, opts) => {
    const list = root.querySelector('[data-region="alerts"]');
    if (!list) {
        return;
    }
    const items = data.items || [];
    if (!items.length) {
        list.replaceChildren(el('li', {}, [empty(str.noalerts)]));
        return;
    }
    list.replaceChildren(...items.map((alert) => {
        const button = el('button', {type: 'button', 'class': 'btn btn-sm btn-outline-primary', text: str.review});
        button.addEventListener('click', () => open(root, alert, str, opts, button));
        return el('li', {'class': 'd-flex align-items-center gap-2 border-bottom py-2'}, [
            el('span', {'class': 'badge ' + (alert.tier === 'atrisk' ? 'text-bg-danger' : 'text-bg-warning'),
                text: alert.tier === 'atrisk' ? str.atrisk : str.watchlist}),
            el('span', {'class': 'me-auto'}, [
                el('span', {'class': 'd-block', text: alert.fullname}),
                el('span', {'class': 'small text-body-secondary', text: fill(str.alertfacts,
                    {recent: num(alert.recent, 1), baseline: num(alert.baseline, 1)})}),
            ]),
            alert.status === 'drafted' ? el('span', {'class': 'badge text-bg-secondary', text: str.drafted}) : '',
            button,
        ]);
    }));
};

/**
 * Opens the drawer for an alert.
 *
 * @param {HTMLElement} root
 * @param {Object} alert
 * @param {Object} str
 * @param {Object} opts
 * @param {HTMLElement} opener Focus returns here.
 */
const open = (root, alert, str, opts, opener) => {
    const drawer = root.querySelector('[data-region="nudge-drawer"]');
    // A draft can arrive when the drawer already shows somebody else.
    drawer.dataset.alertid = alert.id;
    const shown = () => !drawer.hidden && drawer.dataset.alertid === String(alert.id);
    const text = drawer.querySelector('[data-region="drawer-text"]');
    drawer.querySelector('[data-region="drawer-title"]').textContent = fill(str.checkinfor, alert.fullname);
    drawer.querySelector('[data-region="drawer-facts"]').textContent = fill(str.alertfacts,
        {recent: num(alert.recent, 1), baseline: num(alert.baseline, 1)}) + ' ' + fill(str.since, alert.since);
    drawer.querySelector('[data-region="drawer-disclosure"]').textContent = alert.draft ? str.aireview : '';
    text.value = alert.text ?? alert.draft ?? '';
    /**
     * Locks the drawer during a request. Text that is typed while the model writes would be replaced by the draft.
     *
     * @param {boolean} on
     */
    const busy = (on) => {
        alert.busy = on;
        if (!shown()) {
            return;
        }
        text.readOnly = on;
        text.setAttribute('aria-busy', String(on));
        drawer.querySelectorAll('button').forEach((button) => {
            button.disabled = on && button.dataset.action !== 'close-drawer';
        });
    };
    drawer.querySelector('[data-action="draft"]').hidden = !opts.canai;
    drawer.hidden = false;
    busy(!!alert.busy);
    document.body.classList.add('local-aibridge-drawer-open');
    text.focus();

    const close = () => {
        // Closed by mistake: the text is there again after the next click on "Review".
        alert.text = text.value;
        drawer.hidden = true;
        document.body.classList.remove('local-aibridge-drawer-open');
        drawer.removeEventListener('click', onclick);
        drawer.removeEventListener('keydown', onkey);
        opener.focus();
    };
    const onkey = (e) => {
        if (e.key === 'Escape') {
            close();
        }
    };
    const onclick = (e) => {
        const action = e.target.closest('[data-action]')?.dataset.action;
        if (!action && e.target === drawer) {
            close();
            return;
        }
        if (action === 'close-drawer') {
            close();
        } else if (action === 'draft') {
            busy(true);
            callAi('local_aibridge_draft_nudge', {alertid: alert.id})
                // Only the request counts as pending: the draft itself comes from a background task.
                .then(({jobid}) => wait(jobid))
                .then((result) => {
                    alert.draft = result.message || '';
                    alert.text = alert.draft;
                    if (!shown()) {
                        addToast(str.draftready);
                        return;
                    }
                    text.value = alert.draft;
                    drawer.querySelector('[data-region="drawer-disclosure"]').textContent = str.aireview;
                    addToast(str.draftready);
                    return;
                })
                .catch(showError)
                .finally(() => busy(false));
        } else if (action === 'send' || action === 'dismiss') {
            if (action === 'send' && text.value.trim() === '') {
                text.focus();
                return;
            }
            const pending = new Pending('local_aibridge/send');
            busy(true);
            call('local_aibridge_send_nudge', {alertid: alert.id, action, message: action === 'send' ? text.value : ''})
                .then(() => {
                    addToast(action === 'send' ? str.messagesent : str.alertdismissed);
                    if (shown()) {
                        close();
                    }
                    opts.onchange();
                    return;
                })
                .catch(tell)
                .finally(() => {
                    busy(false);
                    pending.resolve();
                });
        }
    };
    drawer.addEventListener('click', onclick);
    drawer.addEventListener('keydown', onkey);
};
