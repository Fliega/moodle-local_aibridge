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
 * AI requests that ask for the acceptance of the AI usage policy first, if it is missing.
 *
 * @module     local_aibridge/policy
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Config from 'core/config';
import ModalEvents from 'core/modal_events';
import ModalSaveCancel from 'core/modal_save_cancel';
import Pending from 'core/pending';
import {getStrings} from 'core/str';
import {add as addToast} from 'core/toast';
import {setPolicyStatus} from 'core_ai/repository';
import {call, tell} from 'local_aibridge/request';

/** @type {number} Longest wait for an answer in milliseconds. The server gives up a model earlier, and may then try another one. */
const LIMIT = 300000;

/**
 * Shows the policy of the site.
 *
 * @returns {Promise<boolean>} Whether the person accepts it.
 */
const ask = async() => {
    const [title, body, save, cancel] = await getStrings(
        ['aiusagepolicy', 'userpolicy', 'acceptai', 'declineaipolicy'].map((key) => ({key, component: 'core_ai'}))
    );
    const modal = await ModalSaveCancel.create({title, body, large: true, removeOnClose: true, buttons: {save, cancel}});
    return new Promise((resolve) => {
        let accepted = false;
        modal.getRoot().on(ModalEvents.save, () => {
            accepted = true;
        });
        modal.getRoot().on(ModalEvents.hidden, () => resolve(accepted));
        modal.show();
    });
};

/**
 * Runs work while the page counts as busy.
 *
 * @param {Function} work Returns a promise.
 * @returns {Promise<*>}
 */
const busy = async(work) => {
    const pending = new Pending('local_aibridge/ai');
    try {
        return await work();
    } finally {
        pending.resolve();
    }
};

/**
 * Calls a web service function that sends a request to a language model.
 *
 * When the person has not accepted the AI usage policy, the server refuses. Then the policy is shown, and the call is
 * repeated after the acceptance. The page does not count as busy while the dialogue is open.
 *
 * @param {string} methodname
 * @param {Object} args
 * @returns {Promise<Object>}
 */
export const callAi = async(methodname, args) => {
    try {
        return await busy(() => call(methodname, args, LIMIT));
    } catch (err) {
        if (err.errorcode !== 'errorpolicy' || !await ask()) {
            throw err;
        }
    }
    return busy(async() => {
        await setPolicyStatus(Config.contextid);
        return call(methodname, args, LIMIT);
    });
};

/**
 * Shows why an AI request failed. A declined policy is a choice, not a fault, so it only gets a short notice.
 *
 * @param {Object} err
 */
export const showError = (err) => {
    if (err.errorcode === 'errorpolicy') {
        addToast(err.message, {type: 'warning', autohide: false, closeButton: true});
        return;
    }
    tell(err);
};
