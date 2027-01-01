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
 * Waiting for a draft that a background task writes.
 *
 * @module     local_aibridge/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {afterEach, beforeEach, mock, test} from 'node:test';
import {load, server, settle, texts} from './kit/moodle.mjs';
import {open, refusal} from './site.mjs';

const JOB = 'local_aibridge_get_job';
let wait;

beforeEach(async() => {
    open();
    await (await load('request')).prepare();
    ({wait} = await load('job'));
    mock.timers.enable({apis: ['setTimeout', 'Date'], now: 1790000000000});
});
afterEach(() => mock.timers.reset());

/** Follows a promise without waiting for it. */
const follow = (promise) => {
    const end = {};
    promise.then((value) => Object.assign(end, {value}), (error) => Object.assign(end, {error: error.message}));
    return end;
};
const pass = async(seconds) => {
    for (let i = 0; i < seconds; i++) {
        mock.timers.tick(1000);
        await settle(3);
    }
};

test('a draft that takes its time', async() => {
    const states = [];
    const answers = [{status: 'queued'}, {status: 'running'}, {status: 'done', result: '{"summary":"p<0.05"}'}];
    server.answers({[JOB]: () => answers.shift()});
    const end = follow(wait(7, (state) => states.push(state)));
    await pass(10);
    assert.deepEqual(end, {value: {summary: 'p<0.05'}});
    assert.deepEqual(states, ['queued', 'running']);
    assert.equal(server.named(JOB).length, 3);
});

for (const state of ['refused', 'down', 'garbage', 'hanging']) {
    test(`server ${state} for a moment: the finished draft still arrives`, async() => {
        server.answers({[JOB]: {status: 'done', result: '{"summary":"Ready"}'}});
        server.state = state;
        const end = follow(wait(7));
        await pass(6);
        assert.deepEqual(end, {});
        server.state = 'ok';
        await pass(25);
        assert.deepEqual(end, {value: {summary: 'Ready'}});
    });
}

test('a server that stays away is given up', async() => {
    server.state = 'refused';
    const end = follow(wait(7));
    await pass(30);
    assert.deepEqual(end, {error: texts.errorconnection});
    assert.equal(server.requests.length, 10);
});

test('an ended session is said at once', async() => {
    server.state = 'loggedout';
    const end = follow(wait(7));
    await pass(1);
    assert.deepEqual(end, {error: texts.errorsession});
});

test('a failed draft gives its reason, a lost one a general sentence', async() => {
    server.answers({[JOB]: {status: 'failed', error: 'The model returned an empty answer.'}});
    let end = follow(wait(7));
    await settle();
    assert.deepEqual(end, {error: 'The model returned an empty answer.'});
    server.answers({[JOB]: {status: 'failed', error: ''}});
    end = follow(wait(7));
    await settle();
    assert.deepEqual(end, {error: texts.errorbackend});
    server.answers({[JOB]: refusal('errornotvisible', 'You cannot see this activity.')});
    end = follow(wait(7));
    await settle();
    assert.deepEqual(end, {error: 'You cannot see this activity.'});
});

test('without cron the wait ends after ten minutes', async() => {
    server.answers({[JOB]: {status: 'queued'}});
    const end = follow(wait(7));
    await pass(598);
    assert.deepEqual(end, {});
    await pass(6);
    assert.deepEqual(end, {error: texts.errorjobtimeout});
    const asked = server.requests.length;
    await pass(10);
    assert.equal(server.requests.length, asked);
});
