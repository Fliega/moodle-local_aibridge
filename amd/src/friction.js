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
 * Friction matrix: effort per learner against success, one dot per activity.
 *
 * The chart is SVG with a table underneath for keyboard and screen reader users.
 *
 * @module     local_aibridge/friction
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {el, svg, empty, percent, num} from 'local_aibridge/util';

const W = 520;
const H = 300;
const PAD = 58;

/**
 * Renders the matrix.
 *
 * @param {HTMLElement} region
 * @param {Object} data {items}
 * @param {Object} str
 */
export const render = (region, data, str) => {
    const items = data.items || [];
    if (!items.length) {
        region.replaceChildren(empty(str.nodata));
        return;
    }
    const maxeffort = Math.max(...items.map((i) => i.effort), 1);
    const x = (effort) => PAD + (effort / maxeffort) * (W - PAD - 12);
    const y = (success) => H - PAD - success * (H - PAD - 12);
    const chart = svg('svg', {viewBox: `0 0 ${W} ${H}`, 'class': 'local-aibridge-friction', role: 'img',
        'aria-label': str.friction});
    // Quadrant shading: the upper-left quarter (high effort, low success) is where learners struggle.
    const midx = x(items.map((i) => i.effort).sort((a, b) => a - b)[Math.floor(items.length / 2)]);
    chart.append(svg('rect', {x: midx, y: y(0.6), width: W - 12 - midx, height: H - PAD - y(0.6),
        'class': 'local-aibridge-friction-zone'}));
    chart.append(svg('line', {x1: PAD, y1: H - PAD, x2: W - 12, y2: H - PAD, 'class': 'local-aibridge-axis'}));
    chart.append(svg('line', {x1: PAD, y1: 12, x2: PAD, y2: H - PAD, 'class': 'local-aibridge-axis'}));
    chart.append(svg('text', {x: (W + PAD) / 2, y: H - 10, 'text-anchor': 'middle', 'class': 'local-aibridge-axis-label',
        text: str.effort}));
    chart.append(svg('text', {x: 12, y: (H - PAD) / 2, 'text-anchor': 'middle', 'class': 'local-aibridge-axis-label',
        transform: `rotate(-90 12 ${(H - PAD) / 2})`, text: str.success}));
    [0, 0.5, 1].forEach((v) => chart.append(svg('text', {x: PAD - 6, y: y(v) + 4, 'text-anchor': 'end',
        'class': 'local-aibridge-tick', text: percent(v)})));
    items.forEach((item) => {
        const struggle = item.quadrant === 'higheffort_lowsuccess';
        const dot = svg('circle', {cx: x(item.effort), cy: y(item.success), r: 6 + Math.min(6, item.learners / 10),
            'class': 'local-aibridge-dot' + (struggle ? ' local-aibridge-dot-friction' : '')});
        dot.append(svg('title', {text: `${item.name}: ${num(item.effort, 1)} / ${percent(item.success)}`}));
        chart.append(dot);
    });
    const rows = items.map((item) => el('tr', {}, [
        el('td', {}, [item.url ? el('a', {href: item.url, text: item.name}) : item.name]),
        el('td', {'class': 'text-end', text: num(item.effort, 1)}),
        el('td', {'class': 'text-end', text: percent(item.success)}),
        el('td', {}, item.quadrant === 'higheffort_lowsuccess'
            ? [el('span', {'class': 'badge text-bg-warning', text: str.struggle})] : []),
    ]));
    const table = el('table', {'class': 'table table-sm mt-2 mb-0'}, [
        el('thead', {}, [el('tr', {}, [el('th', {scope: 'col', text: str.activity}),
            el('th', {scope: 'col', 'class': 'text-end', text: str.effort}),
            el('th', {scope: 'col', 'class': 'text-end', text: str.success}), el('th', {scope: 'col', text: ''})])]),
        el('tbody', {}, rows.slice(0, 8)),
    ]);
    region.replaceChildren(chart, el('div', {'class': 'table-responsive'}, [table]));
};
