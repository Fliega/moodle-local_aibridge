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
 * Weekday by hour heatmap of learner activity.
 *
 * Drawn as a table, not a canvas, so screen readers can read every cell and its value.
 *
 * @module     local_aibridge/heatmap
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {el, fill, num} from 'local_aibridge/util';

/**
 * Renders the heatmap.
 *
 * @param {HTMLElement} region
 * @param {Object} data {cells, max, suppressed}
 * @param {Object} str Strings.
 */
export const render = (region, data, str) => {
    const days = (region.dataset.days || '').split(',').filter((d) => d !== '');
    const table = el('table', {'class': 'local-aibridge-heatmap-table'}, [
        el('caption', {'class': 'visually-hidden', text: str.heatmap}),
    ]);
    const head = el('tr', {}, [el('th', {scope: 'col'}, [el('span', {'class': 'visually-hidden', text: str.weekday})])]);
    for (let h = 0; h < 24; h++) {
        const hour = String(h).padStart(2, '0');
        head.append(el('th', {scope: 'col', 'class': 'small text-body-secondary', text: h % 3 === 0 ? hour : ''},
            [el('span', {'class': 'visually-hidden', text: h % 3 === 0 ? '' : hour})]));
    }
    table.append(el('thead', {}, [head]));
    const body = el('tbody');
    const max = Math.max(1, data.max || 0);
    for (let d = 0; d < 7; d++) {
        const row = el('tr', {}, [el('th', {scope: 'row', 'class': 'small pe-2', text: days[d] || String(d)})]);
        for (let h = 0; h < 24; h++) {
            const cell = (data.cells[d] || [])[h] || {events: 0, suppressed: false};
            const level = cell.suppressed ? 'x' : Math.min(5, Math.ceil((cell.events / max) * 5));
            const label = cell.suppressed ? str.suppressed : fill(str.heatmapcell, {
                day: days[d] || '', hour: String(h).padStart(2, '0') + ':00', events: num(cell.events),
            });
            row.append(el('td', {'class': 'local-aibridge-heat local-aibridge-heat-' + level, title: label},
                [el('span', {'class': 'visually-hidden', text: label})]));
        }
        body.append(row);
    }
    table.append(body);
    const legend = el('div', {'class': 'd-flex align-items-center gap-1 small text-body-secondary mt-2', 'aria-hidden': 'true'},
        [el('span', {'class': 'me-1', text: str.less})]);
    for (let i = 0; i <= 5; i++) {
        legend.append(el('span', {'class': 'local-aibridge-heat local-aibridge-heat-' + i + ' local-aibridge-heat-key'}));
    }
    legend.append(el('span', {'class': 'ms-1', text: str.more}));
    if (data.suppressed) {
        legend.append(el('span', {'class': 'ms-3', text: fill(str.cellssuppressed, data.suppressed)}));
    }
    region.replaceChildren(el('div', {'class': 'table-responsive'}, [table]), legend);
};
