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
 * The dashboard of a course, its alerts and the drawer for a message.
 *
 * @module     local_aibridge/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {afterEach, mock, test} from 'node:test';
import {choose, key, load, seen, server, settle, template, texts, type} from './kit/moodle.mjs';
import {notice, open, refusal} from './site.mjs';

const DATA = 'local_aibridge_query_analytics';
const SEND = 'local_aibridge_send_nudge';
const DRAFT = 'local_aibridge_draft_nudge';
const JOB = 'local_aibridge_get_job';

const EVIL = '<img src=x onerror=alert(1)> & "Co"';
const alert = (id, fullname, more = {}) => ({id, fullname, tier: 'atrisk', recent: 1, baseline: 8.25, since: '1 March', status: 'open',
    draft: null, ...more});

/** Figures of a course: every name in them is one that could break the page. */
const figures = () => ({
    summary: {learners: 60, active: null, activeshare: null, events: 1234, writes: 17, openalerts: 2},
    heatmap: {cells: [[{events: 4, suppressed: false}, {events: 0, suppressed: true}]], max: 4, suppressed: 1},
    friction: {items: [{name: EVIL, url: 'https://moodle.test/mod/page/view.php?id=4', effort: 4.5, success: 0.25, learners: 8,
        quadrant: 'higheffort_lowsuccess'}]},
    attribution: {items: [{name: EVIL, users: 6, nonusers: 5, uplift: -0.12}]},
    psychometrics: {quizid: 3, cmid: 9, quizzes: [{quizid: 3, name: EVIL, selected: true}, {quizid: 4, name: 'Quiz 2'}],
        stats: {attempts: 30, alpha: 0.7, sem: 1.2, ungraded: 1, items: [{slot: 1, name: EVIL, questionid: 71, facility: 0.5,
            discrimination: 0.1, distractorefficiency: null, flag: true, distractors: [{answerid: 5, weak: true}, {answerid: 6}]}]}},
    alerts: {items: [alert(1, 'Ann ' + EVIL), alert(2, 'Zoë O\'Brien', {tier: 'watchlist', draft: 'Hello Zoë, p<0.05', status: 'drafted'})]},
});

const start = async(options = {}, answers = {}) => {
    const document = open(template('course_dashboard', {courseid: 4, contextid: 31, cansend: true, canai: true, cangenerate: true, mink: 5,
        windows: [{days: 7, label: '7 days'}, {days: 28, label: '28 days', selected: true}], types: [{value: 'quiz', label: 'Quiz'}],
        hasgroups: true, groups: [{id: 11, name: 'Lab "B" & co'}], days: ['Mon', 'Tue'].map((label) => ({label})), ...options}));
    const all = figures();
    server.answers({[DATA]: ({widget}) => ({data: JSON.stringify(all[widget])}), ...answers});
    await (await load('dashboard')).init({courseid: 4, contextid: 31, cansend: true, canai: true, cangenerate: true, ...options});
    const region = (name) => document.querySelector(`[data-region="${name}"]`);
    const review = (index = 0) => region('alerts').querySelectorAll('button')[index].click();
    const press = (action) => region('nudge-drawer').querySelector(`[data-action="${action}"]`).click();
    return {document, region, review, press, drawer: region('nudge-drawer'), field: region('drawer-text'), figures: all};
};

afterEach(() => mock.timers.reset());

test('all widgets show the figures, and names stay text', async() => {
    const {document, region} = await start();
    assert.match(region('summary').textContent, /60/);
    assert.match(region('summary').textContent, /< k/);
    for (const name of ['friction', 'attribution', 'psychometrics', 'quizselect', 'alerts']) {
        assert.ok(region(name).textContent.includes(EVIL), name);
    }
    assert.equal(document.querySelector('img'), null);
    assert.equal(region('heatmap').querySelectorAll('td').length, 7 * 24);
    assert.equal(region('heatmap').querySelectorAll('.local-aibridge-heat-x').length, 1);
    assert.deepEqual(seen.exceptions, []);
});

test('empty courses say so in every widget', async() => {
    const none = {summary: {learners: 0, active: 0, activeshare: null, events: 0, writes: 0, openalerts: 0},
        heatmap: {cells: [], max: 0, suppressed: 0}, friction: {items: []}, attribution: {items: []},
        psychometrics: {quizzes: [], stats: null}, alerts: {items: []}};
    const {region} = await start({}, {[DATA]: ({widget}) => ({data: JSON.stringify(none[widget])})});
    assert.equal(region('friction').textContent, texts.nodata);
    assert.equal(region('attribution').textContent, texts.nodata);
    assert.equal(region('psychometrics').textContent, texts.noquizzes);
    assert.equal(region('alerts').textContent, texts.noalerts);
    assert.deepEqual(seen.exceptions, []);
});

test('a slow answer to earlier filters does not replace the current figures', async() => {
    const {document, region} = await start();
    mock.timers.enable({apis: ['setTimeout']});
    const waiting = [];
    server.answers({[DATA]: (args) => new Promise((resolve) => {
        waiting.push({args, answer: (data) => resolve({data: JSON.stringify(data)})});
    })});
    const summary = {learners: 60, active: 9, activeshare: null, events: 0, writes: 0, openalerts: 0};
    choose(document.querySelector('select[name="groupid"]'), '11');
    await settle();
    choose(document.querySelector('select[name="groupid"]'), '0');
    await settle();
    const asked = waiting.filter(({args}) => args.widget === 'summary');
    assert.deepEqual(asked.map(({args}) => args.groupid), [11, 0]);
    asked[1].answer({...summary, learners: 60});
    await settle();
    asked[0].answer({...summary, learners: 15});
    await settle();
    assert.match(region('summary').textContent, /60/);
    assert.doesNotMatch(region('summary').textContent, /15/);
});

test('the chosen quiz is asked for', async() => {
    const {region} = await start();
    choose(region('quizselect').querySelector('select'), '4');
    await settle();
    assert.equal(server.requests.at(-1).args.quizid, 4);
});

test('a dashboard without an answer gives one message', async() => {
    const {document} = await start();
    server.state = 'loggedout';
    choose(document.querySelector('select[name="days"]'), '7');
    await settle(30);
    assert.equal(notice(), texts.errorsession);
    assert.equal(document.querySelectorAll('[role="alert"]').length, 1);
    assert.deepEqual([seen.signin, seen.went], [[], []]);
});

test('a message is sent once, as it stands in the field', async() => {
    const {review, press, drawer, field, figures: all} = await start();
    review();
    assert.deepEqual([drawer.hidden, field.value, document.activeElement === field], [false, '', true]);
    press('send');
    await settle();
    assert.equal(server.named(SEND).length, 0);
    server.answers({[SEND]: {status: 'sent'}});
    type(field, 'Dear Ann, p<0.05 & more 😀');
    all.alerts.items.shift();
    press('send');
    press('send');
    press('dismiss');
    await settle(30);
    assert.deepEqual(server.named(SEND).map(({args}) => args), [{alertid: 1, action: 'send', message: 'Dear Ann, p<0.05 & more 😀'}]);
    assert.equal(drawer.hidden, true);
    assert.deepEqual(seen.toasts.map((one) => one.message), [texts.messagesent]);
    // The next person gets an empty form that works.
    review(0);
    assert.equal(field.value, 'Hello Zoë, p<0.05');
    assert.deepEqual([...drawer.querySelectorAll('button')].filter((button) => button.disabled), []);
    assert.equal(field.readOnly, false);
});

for (const state of ['refused', 'down', 'loggedout']) {
    test(`server ${state}: the message stays in the field and can be sent again`, async() => {
        const {review, press, drawer, field} = await start();
        review();
        type(field, 'Dear Ann, how are you?');
        server.state = state;
        press('send');
        await settle(30);
        assert.deepEqual([drawer.hidden, field.value, field.readOnly], [false, 'Dear Ann, how are you?', false]);
        assert.equal(notice(), texts[state === 'loggedout' ? 'errorsession' : 'errorconnection']);
        server.state = 'ok';
        server.answers({[SEND]: {status: 'sent'}});
        press('send');
        await settle(30);
        assert.deepEqual([drawer.hidden, notice()], [true, '']);
    });
}

test('a drawer that was closed by mistake still holds the text', async() => {
    const {review, drawer, field} = await start();
    review();
    type(field, 'Dear Ann, half a sen');
    key(field, 'Escape');
    assert.equal(drawer.hidden, true);
    review(1);
    assert.equal(field.value, 'Hello Zoë, p<0.05');
    key(field, 'Escape');
    review(0);
    assert.equal(field.value, 'Dear Ann, half a sen');
});

test('the field is locked while the model writes, and open again afterwards', async() => {
    const {review, press, field, region} = await start();
    let finish;
    server.answers({[DRAFT]: {jobid: 9}, [JOB]: () => new Promise((resolve) => {
        finish = () => resolve({status: 'done', result: '{"message":"Dear Ann, n<30"}'});
    })});
    review();
    press('draft');
    await settle();
    assert.deepEqual([field.readOnly, field.getAttribute('aria-busy')], [true, 'true']);
    finish();
    await settle();
    assert.deepEqual([field.value, field.readOnly, field.getAttribute('aria-busy')], ['Dear Ann, n<30', false, 'false']);
    assert.equal(region('drawer-disclosure').textContent, texts.aireview);
});

test('a draft that comes late does not land in the message to somebody else', async() => {
    const {review, press, field} = await start();
    let finish;
    server.answers({[DRAFT]: {jobid: 9}, [JOB]: () => new Promise((resolve) => {
        finish = () => resolve({status: 'done', result: '{"message":"Dear Ann"}'});
    })});
    review(0);
    press('draft');
    await settle();
    press('close-drawer');
    review(1);
    type(field, 'Dear Zoë, my own words');
    finish();
    await settle();
    assert.deepEqual([field.value, field.readOnly], ['Dear Zoë, my own words', false]);
    press('close-drawer');
    review(0);
    assert.equal(field.value, 'Dear Ann');
});

test('a failed draft keeps what was typed before', async() => {
    const {review, press, field} = await start();
    server.answers({[DRAFT]: refusal('errorratelimit', 'Limit reached')});
    review();
    type(field, 'Dear Ann');
    press('draft');
    await settle();
    assert.deepEqual([field.value, field.readOnly, seen.exceptions[0].message], ['Dear Ann', false, 'Limit reached']);
});

test('better options for a weak question are shown as text', async() => {
    const {document, region} = await start();
    server.answers({local_aibridge_generate_content: {jobid: 5}, [JOB]: {status: 'done',
        result: JSON.stringify({distractors: [{replaces: 'p<0.1', text: EVIL, rationale: 'n<30'}]})}});
    const button = region('psychometrics').querySelector('button');
    button.click();
    button.click();
    await settle();
    assert.deepEqual(server.named('generate_content').map(({args}) => [args.questionid, args.weak]), [[71, [5]]]);
    const row = region('proposals-1');
    assert.equal(row.hidden, false);
    assert.ok(row.textContent.includes('p<0.1' + EVIL + 'n<30'));
    assert.equal(document.querySelector('img'), null);
    assert.equal(button.disabled, false);
});
