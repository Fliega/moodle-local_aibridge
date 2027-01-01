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
 * Requests to the server that keep what a person has typed.
 *
 * The module core/ajax opens the page for the login when the session has ended, and a question, a source text or a message
 * is lost. It also waits for ever when the server does not answer. Here the request fails with a sentence for people.
 *
 * @module     local_aibridge/request
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Config from 'core/config';
import Notification from 'core/notification';
import {getStrings} from 'core/str';

/** @type {number} Milliseconds after which a request counts as lost. */
const LIMIT = 60000;

/** @type {string[]} Codes of Moodle for a session that has ended or been replaced. */
const SESSION = ['servicerequireslogin', 'invalidsesskey', 'requireloginerror'];

/** @type {string[]} Texts for a request that got no usable answer. They are also the codes of these errors. */
const KEYS = ['errorconnection', 'errorsession', 'errortimeout'];

let texts = {};

/**
 * Loads the messages. They have to be there before the connection is lost.
 *
 * @returns {Promise<void>}
 */
export const prepare = async() => {
    const [close, ...values] = await getStrings([
        {key: 'closebuttontitle', component: 'core'},
        ...KEYS.map((key) => ({key, component: 'local_aibridge'})),
    ]);
    texts = {close, ...Object.fromEntries(KEYS.map((key, i) => [key, values[i]]))};
};

/** Takes the message about a lost request away. */
const clear = () => document.querySelector('.local-aibridge-notice')?.remove();

/**
 * Says why a request has failed.
 *
 * The dialogue of Moodle loads its parts from the server, so nothing would appear without a connection. Lost requests get a
 * message that is made here.
 *
 * @param {Error} error
 */
export const tell = (error) => {
    if (!KEYS.includes(error?.errorcode)) {
        Notification.exception(error);
        return;
    }
    clear();
    const notice = document.createElement('div');
    notice.className = 'local-aibridge-notice alert alert-danger alert-dismissible shadow';
    notice.setAttribute('role', 'alert');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn-close';
    button.setAttribute('aria-label', texts.close ?? 'Close');
    button.addEventListener('click', clear);
    notice.append(error.message, button);
    document.body.append(notice);
};

/**
 * An error with a code of KEYS.
 *
 * @param {string} code
 * @returns {Error}
 */
const failure = (code) => Object.assign(new Error(texts[code] ?? code), {errorcode: code});

/**
 * Whether the server was not reached or gave no usable answer. Else Moodle has refused the request and says why.
 *
 * @param {Error} error
 * @returns {boolean}
 */
export const isLost = (error) => ['errorconnection', 'errortimeout'].includes(error?.errorcode);

/**
 * Fetches an address, but not for ever.
 *
 * @param {string} url
 * @param {Object} options
 * @param {number} limit Milliseconds.
 * @param {Function} read Reads the body, which counts towards the limit as well.
 * @returns {Promise<*>}
 */
const load = async(url, options, limit, read) => {
    const control = new AbortController();
    let late = false;
    const timer = window.setTimeout(() => {
        late = true;
        control.abort();
    }, limit);
    try {
        return await read(await window.fetch(url, {credentials: 'same-origin', signal: control.signal, ...options}));
    } catch (e) {
        throw failure(late ? 'errortimeout' : 'errorconnection');
    } finally {
        window.clearTimeout(timer);
    }
};

/**
 * Takes over the key of a new session after a login in another tab.
 *
 * Every page holds the key. It counts only when the same person has logged in: at a shared computer, nothing may be sent in
 * the name of the next person.
 *
 * @param {string} used Key of the request that has failed.
 * @returns {Promise<boolean>} Whether there is a new key.
 */
const renewKey = async(used) => {
    if (Config.sesskey !== used) {
        // Another request has failed at the same time and was quicker.
        return true;
    }
    try {
        const page = await load(window.location.href, {}, LIMIT, (response) => response.text());
        const key = page.match(/"sesskey":"(\w+)"/)?.[1];
        const user = page.match(/"userId":(\d+)/)?.[1];
        if (!key || key === used || Number(user) !== Number(Config.userId)) {
            return false;
        }
        Config.sesskey = key;
        return true;
    } catch (e) {
        return false;
    }
};

/**
 * Sends one request.
 *
 * @param {string} methodname
 * @param {Object} args
 * @param {number} limit
 * @returns {Promise<Object>}
 */
const send = async(methodname, args, limit) => {
    const answer = await load(`${Config.wwwroot}/lib/ajax/service.php?sesskey=${Config.sesskey}&info=${methodname}`, {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify([{index: 0, methodname, args}]),
    }, limit, (response) => response.json());
    const result = Array.isArray(answer) ? answer[0] : answer;
    const problem = result?.exception ?? (result?.errorcode ? result : null);
    if (problem) {
        throw Object.assign(new Error(problem.message ?? problem.error), problem);
    }
    if (!result || !('data' in result)) {
        throw failure('errorconnection');
    }
    clear();
    return result.data;
};

/**
 * Calls one web service function. An ended session rejects the promise instead of leaving the page.
 *
 * @param {string} methodname
 * @param {Object} args
 * @param {number} [limit] Milliseconds after which the request counts as lost.
 * @returns {Promise<Object>}
 */
export const call = async(methodname, args, limit = LIMIT) => {
    const used = Config.sesskey;
    try {
        return await send(methodname, args, limit);
    } catch (e) {
        if (!SESSION.includes(e.errorcode)) {
            throw e;
        }
        if (!await renewKey(used)) {
            throw failure('errorsession');
        }
        return send(methodname, args, limit);
    }
};
