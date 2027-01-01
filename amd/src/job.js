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
 * Waits for a background AI job.
 *
 * @module     local_aibridge/job
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';
import {call, isLost} from 'local_aibridge/request';

/** @type {number} Polling interval in milliseconds. */
const INTERVAL = 2000;

/** @type {number} Longest wait for the state of a job, in milliseconds. */
const LIMIT = 20000;

/** @type {number} Give up after this many milliseconds. Small CPU servers can need minutes. */
const TIMEOUT = 600000;

/** @type {number} Requests in a row that may fail before the wait ends. A short outage must not lose a finished draft. */
const MAX_FAILURES = 10;

/**
 * Polls until the job is done or failed.
 *
 * @param {number} jobid
 * @param {Function} [onstatus] Called with "queued" or "running".
 * @returns {Promise<Object>} The parsed result.
 */
export const wait = (jobid, onstatus) => new Promise((resolve, reject) => {
    const started = Date.now();
    let failures = 0;
    const stop = (key) => getString(key, 'local_aibridge').then((text) => reject(new Error(text))).catch(reject);
    const poll = () => {
        call('local_aibridge_get_job', {jobid}, LIMIT).then((job) => {
            failures = 0;
            if (job.status === 'done') {
                resolve(JSON.parse(job.result || '{}'));
                return;
            }
            if (job.status === 'failed') {
                if (job.error) {
                    reject(new Error(job.error));
                } else {
                    stop('errorbackend');
                }
                return;
            }
            if (onstatus) {
                onstatus(job.status);
            }
            if (Date.now() - started > TIMEOUT) {
                stop('errorjobtimeout');
                return;
            }
            setTimeout(poll, INTERVAL);
            return;
        }).catch((error) => {
            failures++;
            if (!isLost(error) || failures >= MAX_FAILURES) {
                reject(error);
                return;
            }
            setTimeout(poll, INTERVAL);
        });
    };
    poll();
});
