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
 * Optional in-browser embeddings with WebGPU, for pages that want semantic search without a server model.
 *
 * Off by default. The admin must host a Transformers.js build on the Moodle server (setting webgpulibrary); the
 * plugin never loads code from a CDN. Work runs in a module worker so the page stays responsive, and the bridge
 * reports unavailability instead of falling back silently to a slow CPU path.
 *
 * @module     local_aibridge/webgpu_bridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Config from 'core/config';

/** @type {Worker|null} */
let worker = null;
/** @type {number} */
let nextid = 1;
/** @type {Map<number, Object>} */
const waiting = new Map();

/**
 * Whether the browser has WebGPU.
 *
 * @returns {Promise<boolean>}
 */
export const supported = async() => {
    if (!window.navigator.gpu) {
        return false;
    }
    try {
        return !!(await window.navigator.gpu.requestAdapter());
    } catch {
        return false;
    }
};

/**
 * Starts the worker.
 *
 * @param {Object} opts {library: site-relative URL of transformers.min.js, model: model id}
 * @returns {Promise<boolean>} False when WebGPU or the library is not available.
 */
export const start = async(opts) => {
    if (worker) {
        return true;
    }
    if (!opts || !opts.library || !(await supported())) {
        return false;
    }
    const workerurl = Config.wwwroot + '/local/aibridge/webgpu/worker.js';
    worker = new window.Worker(workerurl, {type: 'module'});
    worker.addEventListener('message', (e) => {
        const job = waiting.get(e.data.id);
        if (!job) {
            return;
        }
        waiting.delete(e.data.id);
        if (e.data.error) {
            job.reject(new Error(e.data.error));
        } else {
            job.resolve(e.data.vectors);
        }
    });
    return send({type: 'init', library: Config.wwwroot + opts.library, model: opts.model}).then(() => true, () => {
        worker.terminate();
        worker = null;
        return false;
    });
};

/**
 * Sends a message to the worker.
 *
 * @param {Object} message
 * @returns {Promise<*>}
 */
const send = (message) => new Promise((resolve, reject) => {
    const id = nextid++;
    waiting.set(id, {resolve, reject});
    worker.postMessage(Object.assign({id}, message));
});

/**
 * Embeds texts.
 *
 * @param {string[]} texts
 * @returns {Promise<number[][]>}
 */
export const embed = (texts) => {
    if (!worker) {
        return Promise.reject(new Error('webgpu bridge not started'));
    }
    return send({type: 'embed', texts});
};

/**
 * Cosine similarity.
 *
 * @param {number[]} a
 * @param {number[]} b
 * @returns {number}
 */
export const cosine = (a, b) => {
    let dot = 0;
    let na = 0;
    let nb = 0;
    for (let i = 0; i < a.length; i++) {
        dot += a[i] * b[i];
        na += a[i] * a[i];
        nb += b[i] * b[i];
    }
    return na && nb ? dot / Math.sqrt(na * nb) : 0;
};
