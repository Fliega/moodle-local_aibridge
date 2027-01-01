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
 * The tutor on the page of an activity.
 *
 * @module     local_aibridge/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {key, load, seen, send, server, settle, template, texts, type} from './kit/moodle.mjs';
import {calls, notice, open, refusal} from './site.mjs';

const ASK = 'local_aibridge_ask_tutor';

const start = async() => {
    const document = open(`<div id="page">${template('tutor_panel', {cmid: 12, uniqid: 't1'})}</div>`);
    await (await load('tutor')).init(12);
    const find = (selector) => document.querySelector(selector);
    find('[data-action="toggle-tutor"]').click();
    return {field: find('textarea'), form: find('[data-region="form"]'), log: find('[data-region="log"]'),
        button: find('button[type="submit"]'), panel: find('.local-aibridge-tutor-panel'), toggle: find('[data-action="toggle-tutor"]')};
};

test('question and answer are shown as text, with the name of the model', async() => {
    const {field, log, button} = await start();
    server.answers({[ASK]: {answer: '<img src=x onerror=alert(1)> Is p<0.05?', disclosure: 'small:3b & more'}});
    type(field, 'What does n<30 mean?');
    button.click();
    assert.equal(button.disabled, true);
    button.click();
    await settle();
    assert.deepEqual(server.named(ASK).map(({args}) => args), [{cmid: 12, question: 'What does n<30 mean?', mode: 'socratic_tutor'}]);
    assert.match(log.textContent, /What does n<30 mean\?.*<img src=x onerror=alert\(1\)> Is p<0\.05\?small:3b & more/);
    assert.equal(log.querySelector('img'), null);
    assert.deepEqual([field.value, button.disabled], ['', false]);
});

test('an empty question is not sent, and the hint has a mode of its own', async() => {
    const {field, form, button} = await start();
    type(field, '  \n ');
    button.click();
    await settle();
    assert.deepEqual(calls(), []);
    server.answers({[ASK]: {answer: 'Think of the middle.', disclosure: ''}});
    form.elements.hint.checked = true;
    type(field, 'Median?');
    button.click();
    await settle();
    assert.equal(server.requests[0].args.mode, 'hint_only');
});

for (const state of ['refused', 'down', 'garbage', 'loggedout']) {
    test(`server ${state}: the question is back in its field`, async() => {
        const {field, log, button} = await start();
        server.state = state;
        type(field, 'What does n<30 mean?');
        button.click();
        await settle();
        assert.equal(field.value, 'What does n<30 mean?');
        assert.equal(log.textContent, '');
        assert.equal(button.disabled, false);
        assert.equal(notice(), texts[state === 'loggedout' ? 'errorsession' : 'errorconnection']);
        assert.deepEqual([seen.signin, seen.went], [[], []]);
    });
}

test('a refused question does not replace the next one', async() => {
    const {field, button} = await start();
    let refuse;
    server.answers({[ASK]: () => new Promise((resolve, reject) => {
        refuse = () => reject(refusal('errorratelimit', 'Limit'));
    })});
    type(field, 'First');
    button.click();
    await settle();
    type(field, 'Second');
    refuse();
    await settle();
    assert.equal(field.value, 'Second');
});

test('the policy is asked for once, and a refusal of it keeps the question', async() => {
    const {field, button} = await start();
    let accepted = false;
    server.answers({[ASK]: () => {
        if (!accepted) {
            throw refusal('errorpolicy', 'Please accept');
        }
        return {answer: 'Good', disclosure: ''};
    }});
    type(field, 'Why?');
    button.click();
    await settle();
    seen.modals[0].press('cancel');
    await settle();
    assert.deepEqual([field.value, seen.exceptions.length, seen.toasts.map((one) => one.message)], ['Why?', 0, ['Please accept']]);
    button.click();
    await settle();
    accepted = true;
    seen.modals[1].press('save');
    await settle();
    assert.deepEqual(calls(), [ASK, ASK, 'core_ai_set_policy_status', ASK]);
    assert.equal(field.value, '');
});

test('Escape closes the panel and returns the focus', async() => {
    const {field, panel, toggle} = await start();
    assert.deepEqual([panel.hidden, toggle.getAttribute('aria-expanded'), document.activeElement === field], [false, 'true', true]);
    type(field, 'Half a ques');
    key(field, 'Escape');
    assert.deepEqual([panel.hidden, toggle.getAttribute('aria-expanded'), document.activeElement === toggle], [true, 'false', true]);
    send(toggle, 'click');
    assert.equal(field.value, 'Half a ques');
});
