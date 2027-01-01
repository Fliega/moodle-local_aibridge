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
 * The AI studio, questions about figures, and the list of failed deliveries.
 *
 * @module     local_aibridge/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {load, seen, send, server, settle, template, text, texts, type} from './kit/moodle.mjs';
import {notice, open, refusal} from './site.mjs';

const GENERATE = 'local_aibridge_generate_content';
const JOB = 'local_aibridge_get_job';
const QUERY = 'local_aibridge_nl_query';
const REPLAY = 'local_aibridge_replay_dlq';

const studio = async() => {
    const document = open(template('studio', {courseid: 4, sesskey: 'abc', actionurl: 'https://moodle.test/local/aibridge/generate.php?id=4',
        hassources: true, sources: [{cmid: 7, name: 'n<30 & more', type: 'Page'}], hasassignments: true,
        assignments: [{cmid: 9, name: 'Report 1'}], canimport: true, provider: 'Mock', saved: null}));
    await (await load('studio')).init(4);
    const find = (selector) => document.querySelector(selector);
    return {document, find, request: find('[data-region="request"]'), save: find('[data-region="save"]'), status: find('[data-region="status"]'),
        source: find('#aib-text'), draft: find('#aib-draft'), generate: find('[data-region="request"] button[type="submit"]')};
};
const job = (result) => ({[GENERATE]: {jobid: 21}, [JOB]: {status: 'done', result: JSON.stringify(result)}});

test('a draft of questions: one request, names as text, the draft in its field', async() => {
    const {document, source, draft, save, generate} = await studio();
    server.answers(job({xml: '<quiz>n&lt;30</quiz>', questions: [{name: '<b>Mean</b> & n<30'}], errors: ['Question 2 has no text'],
        redactions: 2}));
    type(source, 'The mean of n<30 values');
    generate.click();
    generate.click();
    await settle();
    assert.deepEqual(server.named(GENERATE).map(({args}) => args), [{courseid: 4, purpose: 'quiz_xml', cmid: 0, text: 'The mean of n<30 values',
        topic: '', count: 5}]);
    assert.deepEqual([save.hidden, draft.value, save.elements.jobid.value, save.elements.format.value], [false, '<quiz>n&lt;30</quiz>', '21', 'xml']);
    const preview = document.querySelector('[data-region="preview"]');
    assert.ok(preview.textContent.includes('<b>Mean</b> & n<30'));
    assert.equal(preview.querySelector('b'), null);
    assert.ok(preview.textContent.includes('Question 2 has no text'));
    assert.equal(generate.disabled, false);
});

test('without a source nothing is sent', async() => {
    const {status, source, generate} = await studio();
    generate.click();
    await settle();
    assert.equal(server.requests.length, 0);
    assert.equal(status.textContent, texts.nosource);
    assert.equal(document.activeElement, source);
});

for (const state of ['refused', 'down', 'loggedout']) {
    test(`server ${state}: the source stays, and so does the draft of before with its changes`, async() => {
        const {source, draft, save, generate} = await studio();
        type(source, 'First source');
        server.answers(job({xml: '<quiz></quiz>', questions: [{name: 'One'}]}));
        generate.click();
        await settle();
        type(draft, 'Changed by hand, n<30');
        type(source, 'Second source');
        server.state = state;
        generate.click();
        await settle();
        assert.equal(source.value, 'Second source');
        assert.deepEqual([save.hidden, draft.value, save.elements.jobid.value], [false, 'Changed by hand, n<30', '21']);
        assert.equal(notice(), texts[state === 'loggedout' ? 'errorsession' : 'errorconnection']);
        assert.deepEqual([seen.signin, seen.went, generate.disabled], [[], [], false]);
    });
}

test('a first draft that fails shows no empty form', async() => {
    const {source, save, generate} = await studio();
    server.answers({[GENERATE]: refusal('errortoomanyjobs', 'Too many')});
    type(source, 'Text');
    generate.click();
    await settle();
    assert.equal(save.hidden, true);
});

test('a draft without a readable question shows the answer of the model', async() => {
    const {document, source, draft, generate} = await studio();
    server.answers(job({questions: [], draft: 'Q1: mean {', errors: []}));
    type(source, 'Text');
    generate.click();
    await settle();
    assert.equal(draft.value, 'Q1: mean {');
    assert.ok(document.querySelector('[data-region="preview"]').textContent.includes(texts.errornoquestions));
});

test('a rubric has its own button, and a double click saves once', async() => {
    const {find, source, save, draft, generate} = await studio();
    find('#aib-p-rubric').checked = true;
    send(find('#aib-p-rubric'), 'change');
    assert.equal(find('[data-region="countfield"]').hidden, true);
    server.answers(job({criteria: [{description: 'Use of p<0.05', levels: []}]}));
    type(source, 'Text');
    generate.click();
    await settle();
    assert.equal(JSON.parse(draft.value).criteria[0].description, 'Use of p<0.05');
    assert.deepEqual([find('[data-action="rubric"]').hidden, find('[data-action="import"]').hidden, find('[data-region="rubrictarget"]').hidden],
        [false, true, false]);
    const results = [];
    for (let i = 0; i < 2; i++) {
        send(find('[data-action="rubric"]'), 'mousedown');
        results.push(send(save, 'submit'));
    }
    assert.deepEqual(results, [true, false]);
    send(window, 'pageshow');
    assert.equal(send(save, 'submit'), true);
});

const question = async() => {
    const document = open('<form><input name="question"><button type="submit">Ask</button></form><div id="out"></div>');
    const form = document.querySelector('form');
    await (await load('nl_analytics')).init(form, document.querySelector('#out'), 31);
    return {document, form, field: form.elements.question, button: form.querySelector('button'), out: document.querySelector('#out')};
};

test('figures for a question in plain words', async() => {
    const {document, field, button, out} = await question();
    server.answers({[QUERY]: ({question: asked}) => ({spec: '{"metric":"events","compare":"previous_window"}', errors: [], provider: 'mock',
        model: '', suppressed: 1, rows: JSON.stringify([{label: '<img src=x> ' + asked, value: 12, previous: 6, change: 1},
            {label: 'Quiz', value: null, previous: null, change: null}])})});
    type(field, 'p<0.05?');
    button.click();
    button.click();
    await settle();
    assert.equal(server.named(QUERY).length, 1);
    assert.ok(out.textContent.includes('<img src=x> p<0.05?'));
    assert.equal(document.querySelector('img'), null);
    assert.equal(field.value, 'p<0.05?');
});

test('no rows, an unusable question and a lost request each say what happened', async() => {
    const {field, button, out} = await question();
    type(field, 'Tell me a joke');
    server.answers({[QUERY]: {spec: '{}', errors: ['metric'], rows: '[]', suppressed: 0}});
    button.click();
    await settle();
    assert.ok(out.textContent.includes(texts.nlinvalid + ' metric'));
    server.answers({[QUERY]: {spec: '{"metric":"events"}', errors: [], rows: '[]', suppressed: 0}});
    button.click();
    await settle();
    assert.ok(out.textContent.includes(texts.nlnorows));
    server.state = 'loggedout';
    button.click();
    await settle();
    assert.equal(out.textContent, '');
    assert.deepEqual([field.value, notice(), button.disabled], ['Tell me a joke', texts.errorsession, false]);
});

const deliveries = async() => {
    const document = open(`<div data-region="local-aibridge-dlq"><input type="checkbox" data-action="selectall">
        <input type="checkbox" name="dlqid" value="4"><input type="checkbox" name="dlqid" value="8">
        <button data-action="replay">Replay</button><button data-action="discard">Discard</button>
        <button data-action="replayall">All</button></div>`);
    await (await load('dlq_manager')).init();
    return {press: (action) => document.querySelector(`[data-action="${action}"]`).click(),
        boxes: [...document.querySelectorAll('input[name="dlqid"]')]};
};

test('failed deliveries are put back once, also after a double click', async() => {
    const {press, boxes} = await deliveries();
    server.answers({[REPLAY]: ({ids}) => ({count: ids.length})});
    press('replay');
    await settle();
    assert.equal(server.requests.length, 0);
    boxes[1].checked = true;
    press('replay');
    press('replay');
    press('replayall');
    await settle();
    assert.deepEqual(server.requests.map(({args}) => args), [{ids: [8], action: 'replay'}]);
    assert.deepEqual([seen.toasts[0].message, seen.went], [text('replayed', 'local_aibridge', 1), ['reload']]);
});

test('a failed attempt can be repeated, and discarding asks first', async() => {
    const {press, boxes} = await deliveries();
    boxes[0].checked = true;
    server.state = 'down';
    press('replay');
    await settle();
    assert.equal(notice(), texts.errorconnection);
    server.state = 'ok';
    server.answers({[REPLAY]: {count: 1}});
    press('discard');
    await settle();
    assert.equal(server.requests.length, 1);
    seen.questions[0].answer(false);
    await settle();
    assert.equal(server.requests.length, 1);
    press('discard');
    await settle();
    seen.questions[1].answer(true);
    await settle();
    assert.deepEqual(server.requests.at(-1).args, {ids: [4], action: 'discard'});
});
