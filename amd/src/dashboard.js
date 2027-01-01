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
 * CoursePulse course dashboard: loads each widget and redraws on filter changes.
 *
 * @module     local_aibridge/dashboard
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */


import Pending from 'core/pending';
import {call, tell} from 'local_aibridge/request';
import {el, empty, fill, percent, num, strings} from 'local_aibridge/util';
import * as Heatmap from 'local_aibridge/heatmap';
import * as Friction from 'local_aibridge/friction';
import * as Psychometrics from 'local_aibridge/psychometrics';
import * as Nudges from 'local_aibridge/nudge_drawer';
import * as NlAnalytics from 'local_aibridge/nl_analytics';

/** @type {string[]} Strings used by the dashboard and its widgets. */
const KEYS = ['learners', 'activelearners', 'events', 'submissionsposts', 'openalerts', 'heatmap', 'weekday', 'suppressed',
    'heatmapcell', 'less', 'more', 'cellssuppressed', 'nodata', 'friction', 'effort', 'success', 'struggle', 'activity',
    'noquizzes', 'quiz', 'toofewattempts', 'attempts', 'alpha', 'sem', 'repairdistractors', 'review', 'slot', 'question',
    'facility', 'discrimination', 'distractorefficiency', 'working', 'proposals', 'aireview', 'editquestion',
    'proposalsready', 'noalerts', 'atrisk', 'watchlist', 'alertfacts', 'drafted', 'checkinfor', 'since', 'draftready',
    'messagesent', 'alertdismissed', 'users', 'nonusers', 'uplift', 'resource', 'associationnote', 'ofall',
    'ungradedquestions'];

/**
 * Starts the dashboard.
 *
 * @param {Object} opts {courseid, contextid, cansend, canai, cangenerate, view}
 */
export const init = async(opts) => {
    const root = document.querySelector(`[data-region="local-aibridge-dashboard"][data-courseid="${opts.courseid}"]`);
    if (!root) {
        return;
    }
    const str = await strings(KEYS);
    const form = root.querySelector('[data-region="filters"]');
    const state = {quizid: 0};
    const filters = () => ({
        courseid: opts.courseid,
        days: parseInt(form.elements.days.value, 10),
        type: form.elements.type.value,
        groupid: form.elements.groupid ? parseInt(form.elements.groupid.value, 10) : 0,
    });
    const region = (name) => root.querySelector(`[data-region="${name}"]`);

    // A slow answer to earlier filters must not replace the figures of the current ones.
    const latest = {};
    const load = (widget, extra, render) => {
        const turn = latest[widget] = (latest[widget] ?? 0) + 1;
        return call('local_aibridge_query_analytics', Object.assign(filters(), {widget}, extra)).then((result) => {
            if (turn === latest[widget]) {
                render(JSON.parse(result.data));
            }
            return;
        });
    };

    const psychometrics = () => load('psychometrics', {quizid: state.quizid}, (data) => {
        Psychometrics.render(region('psychometrics'), region('quizselect'), data, str, {
            courseid: opts.courseid, cangenerate: opts.cangenerate,
            onquiz: showQuiz,
        });
    });
    /**
     * Show the statistics of another quiz.
     *
     * @param {Number} quizid
     */
    function showQuiz(quizid) {
        state.quizid = quizid;
        psychometrics().catch(tell);
    }
    const alerts = () => opts.cansend ? load('alerts', {}, (data) => {
        Nudges.render(root, data, str, {canai: opts.canai, onchange: refresh});
    }) : Promise.resolve();

    const refresh = () => {
        const pending = new Pending('local_aibridge/dashboard');
        return Promise.all([
            load('summary', {}, (data) => summary(region('summary'), data, str)),
            load('heatmap', {}, (data) => Heatmap.render(region('heatmap'), data, str)),
            load('friction', {}, (data) => Friction.render(region('friction'), data, str)),
            load('attribution', {}, (data) => attribution(region('attribution'), data, str)),
            psychometrics(),
            alerts(),
        ]).catch(tell).finally(() => pending.resolve());
    };

    form.addEventListener('change', refresh);
    form.addEventListener('submit', (e) => e.preventDefault());
    const nlform = region('nlform');
    if (nlform) {
        NlAnalytics.init(nlform, region('nlresult'), opts.contextid);
    }
    await refresh();
    if (opts.view === 'alerts' && region('alerts')) {
        region('alerts').scrollIntoView();
    }
};

/**
 * Headline cards.
 *
 * @param {HTMLElement} target
 * @param {Object} data
 * @param {Object} str
 */
const summary = (target, data, str) => {
    const card = (label, value, note) => el('div', {'class': 'col-6 col-lg-3'}, [
        el('div', {'class': 'card h-100'}, [el('div', {'class': 'card-body'}, [
            el('div', {'class': 'small text-body-secondary', text: label}),
            el('div', {'class': 'fs-3 fw-semibold', text: value}),
            note ? el('div', {'class': 'small text-body-secondary', text: note}) : '',
        ])]),
    ]);
    target.replaceChildren(
        card(str.learners, num(data.learners)),
        card(str.activelearners, data.active === null ? '< k' : num(data.active),
            data.activeshare === null ? '' : fill(str.ofall, percent(data.activeshare))),
        card(str.events, data.events === null ? '< k' : num(data.events),
            data.writes === null ? '' : fill(str.submissionsposts, num(data.writes))),
        card(str.openalerts, num(data.openalerts)),
    );
};

/**
 * Resource attribution bars.
 *
 * @param {HTMLElement} target
 * @param {Object} data {items}
 * @param {Object} str
 */
const attribution = (target, data, str) => {
    const items = (data.items || []).slice(0, 10);
    if (!items.length) {
        target.replaceChildren(empty(str.nodata));
        return;
    }
    const max = Math.max(...items.map((i) => Math.abs(i.uplift)), 0.01);
    const rows = items.map((item) => {
        const width = Math.round((Math.abs(item.uplift) / max) * 100);
        return el('tr', {}, [
            el('td', {text: item.name}),
            el('td', {'class': 'text-end small text-body-secondary', text: `${num(item.users)} / ${num(item.nonusers)}`}),
            el('td', {'class': 'w-50'}, [el('div', {'class': 'local-aibridge-bar-track'}, [
                el('div', {'class': 'local-aibridge-bar ' + (item.uplift < 0 ? 'local-aibridge-bar-neg' : ''),
                    style: `width: ${width}%`}),
            ])]),
            el('td', {'class': 'text-end text-nowrap', text: (item.uplift > 0 ? '+' : '') + Math.round(item.uplift * 100) + ' pp'}),
        ]);
    });
    target.replaceChildren(el('div', {'class': 'table-responsive'}, [el('table', {'class': 'table table-sm align-middle mb-1'}, [
        el('thead', {}, [el('tr', {}, [str.resource, str.users + ' / ' + str.nonusers, str.uplift, ''].map((h) =>
            el('th', {scope: 'col', text: h})))]),
        el('tbody', {}, rows),
    ])]), el('p', {'class': 'small text-body-secondary mb-0', text: str.associationnote}));
};
