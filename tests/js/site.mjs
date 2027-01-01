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
 * A page of the plugin for the JavaScript tests.
 *
 * @module     local_aibridge/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {page, server, stub, text, texts} from './kit/moodle.mjs';

/**
 * Opens a page. Texts that are filled in later come with their placeholders, as from Moodle.
 *
 * @param {string} html
 * @returns {Document}
 */
export const open = (html) => {
    const document = page(html);
    const one = ({key, component, param}) => {
        if (param === undefined && component === 'local_aibridge' && key in texts) {
            return texts[key];
        }
        return text(key, component ?? 'core', param);
    };
    stub('core/str', {
        getString: async(key, component, param) => one({key, component, param}),
        getStrings: async(list) => list.map(one),
    });
    stub('core_ai/repository', {
        setPolicyStatus: async(contextid) => {
            server.requests.push({name: 'core_ai_set_policy_status', args: {contextid}});
            return {success: true};
        },
    });
    return document;
};

/** Error of a web service. */
export const refusal = (errorcode, message = errorcode) => Object.assign(new Error(message), {errorcode});

/** Names of the services that were called, in their order. */
export const calls = () => server.requests.map(({name}) => name);

/** Message about a lost request that a person sees now, without the help of the server. */
export const notice = () => globalThis.document.querySelector('.local-aibridge-notice')?.textContent ?? '';
