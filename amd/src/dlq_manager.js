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
 * Dead-letter queue: replay or delete selected events.
 *
 * @module     local_aibridge/dlq_manager
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import Pending from 'core/pending';
import {add as addToast} from 'core/toast';
import {call, tell} from 'local_aibridge/request';
import {strings, fill} from 'local_aibridge/util';

/**
 * Wires the DLQ table.
 */
export const init = async() => {
    const root = document.querySelector('[data-region="local-aibridge-dlq"]');
    if (!root) {
        return;
    }
    const str = await strings(['replayed', 'discarded', 'confirmdiscard', 'confirm', 'discard', 'cancel']);
    const selected = () => [...root.querySelectorAll('input[name="dlqid"]:checked')].map((i) => parseInt(i.value, 10));
    const all = root.querySelector('[data-action="selectall"]');
    if (all) {
        all.addEventListener('change', () => root.querySelectorAll('input[name="dlqid"]').forEach((i) => {
            i.checked = all.checked;
        }));
    }
    let busy = false;
    const run = (action, ids) => {
        // A second click would put the same events into the queue once more. The page loads again after a success.
        if (busy) {
            return Promise.resolve();
        }
        busy = true;
        const pending = new Pending('local_aibridge/dlq');
        return call('local_aibridge_replay_dlq', {ids, action})
            .then(({count}) => {
                addToast(fill(action === 'replay' ? str.replayed : str.discarded, count));
                window.location.reload();
                return;
            })
            .catch((error) => {
                busy = false;
                tell(error);
            })
            .finally(() => pending.resolve());
    };
    root.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action="replay"], [data-action="discard"], [data-action="replayall"]');
        if (!button) {
            return;
        }
        const action = button.dataset.action;
        const ids = action === 'replayall' ? [] : selected();
        if (action !== 'replayall' && !ids.length) {
            return;
        }
        if (action === 'discard') {
            Notification.saveCancelPromise(str.confirm, fill(str.confirmdiscard, ids.length), str.discard)
                .then(() => run('discard', ids))
                .catch(() => null);
            return;
        }
        run('replay', ids);
    });
};
