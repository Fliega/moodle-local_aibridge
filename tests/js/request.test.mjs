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
 * What happens to a request when the server is away, slow, broken, or has ended the session.
 *
 * @module     local_aibridge/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {afterEach, mock, test} from 'node:test';
import {load, modules, seen, server, settle, texts} from './kit/moodle.mjs';
import {notice, open, refusal} from './site.mjs';

const SERVICE = 'local_aibridge_nl_query';

const start = async() => {
    open();
    const request = await load('request');
    await request.prepare();
    return request;
};

afterEach(() => mock.timers.reset());

test('every module loads', async() => {
    for (const name of modules()) {
        open();
        assert.ok(await load(name), name);
    }
});

test('an answer and a refusal of Moodle arrive unchanged', async() => {
    const {call} = await start();
    server.answers({[SERVICE]: ({question}) => ({rows: question})});
    assert.deepEqual(await call(SERVICE, {question: 'p<0.05 & "x"'}), {rows: 'p<0.05 & "x"'});
    server.answers({[SERVICE]: refusal('errorratelimit', 'You have reached the limit')});
    await assert.rejects(call(SERVICE, {}), {errorcode: 'errorratelimit', message: 'You have reached the limit'});
});

for (const [state, code] of [['refused', 'errorconnection'], ['down', 'errorconnection'], ['garbage', 'errorconnection'], ['loggedout', 'errorsession']]) {
    test(`server ${state}: a sentence for people, and the page stays`, async() => {
        const {call} = await start();
        server.state = state;
        await assert.rejects(call(SERVICE, {}), {errorcode: code, message: texts[code]});
        assert.deepEqual([seen.signin, seen.went], [[], []]);
    });
}

test('a server that never answers is given up after a minute', async() => {
    const {call} = await start();
    mock.timers.enable({apis: ['setTimeout']});
    server.state = 'hanging';
    const failed = assert.rejects(call(SERVICE, {}), {errorcode: 'errortimeout', message: texts.errortimeout});
    let ended = false;
    failed.then(() => {
        ended = true;
        return;
    });
    await settle();
    mock.timers.tick(59000);
    await settle();
    assert.equal(ended, false);
    mock.timers.tick(1000);
    await failed;
});

test('after a new login in another tab, the request is sent once more with the new key', async() => {
    const {call} = await start();
    let key = 'old';
    server.answers({
        [SERVICE]: () => {
            if (key === 'old') {
                key = 'new';
                throw refusal('invalidsesskey');
            }
            return {rows: 'done'};
        },
        'page.php': '<script>M.cfg = {"sesskey":"abc123","userId":3}</script>',
    });
    assert.deepEqual(await call(SERVICE, {question: 'n<30'}), {rows: 'done'});
    assert.deepEqual(server.named(SERVICE).map(({args}) => args.question), ['n<30', 'n<30']);
});

test('two requests that fail at the same moment after a new login both go through with the new key', async() => {
    const {call} = await start();
    const config = stubsOfMoodle('core/config');
    const old = config.sesskey;
    server.answers({
        [SERVICE]: () => {
            if (config.sesskey === old) {
                throw refusal('invalidsesskey');
            }
            return {done: true};
        },
        'page.php': 'M.cfg = {"sesskey":"fresh","userId":3}',
    });
    const ask = () => call(SERVICE, {});
    assert.deepEqual(await Promise.all([ask(), ask()]), [{done: true}, {done: true}]);
});

test('nothing is sent in the name of the next person at the same computer', async() => {
    const {call} = await start();
    server.answers({
        [SERVICE]: refusal('invalidsesskey'),
        'page.php': '<script>M.cfg = {"sesskey":"abc123","userId":44}</script>',
    });
    await assert.rejects(call(SERVICE, {}), {errorcode: 'errorsession'});
    assert.equal(server.named(SERVICE).length, 1);
});

test('the message about a lost request can be closed, others come from Moodle', async() => {
    const {call, tell} = await start();
    server.state = 'refused';
    await call(SERVICE, {}).catch(tell);
    await call(SERVICE, {}).catch(tell);
    const notices = document.querySelectorAll('.local-aibridge-notice');
    assert.deepEqual([notices.length, notices[0].getAttribute('role'), notice()], [1, 'alert', texts.errorconnection]);
    notices[0].querySelector('button').click();
    assert.equal(notice(), '');
    server.state = 'ok';
    server.answers({[SERVICE]: refusal('errorratelimit', 'Limit')});
    await call(SERVICE, {}).catch(tell);
    assert.deepEqual([notice(), seen.exceptions.map((one) => one.message)], ['', ['Limit']]);
});
