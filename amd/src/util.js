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
 * Small helpers shared by the CoursePulse and AI studio modules.
 *
 * Everything that comes from the server is put into the page with textContent, never as HTML.
 *
 * @module     local_aibridge/util
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* eslint-disable no-nested-ternary */

import Ajax from 'core/ajax';
import {getStrings} from 'core/str';

/**
 * Creates an element.
 *
 * @param {string} tag
 * @param {Object} [attrs] Attributes; "text" sets textContent, "class" the class list.
 * @param {Array<Node|string>} [children]
 * @returns {HTMLElement}
 */
export const el = (tag, attrs = {}, children = []) => {
    const node = document.createElement(tag);
    Object.entries(attrs).forEach(([key, value]) => {
        if (value === null || value === undefined || value === false) {
            return;
        }
        if (key === 'text') {
            node.textContent = String(value);
        } else if (key === 'class') {
            node.className = value;
        } else if (/^data[A-Z]/.test(key)) {
            node.dataset[key[4].toLowerCase() + key.slice(5)] = String(value);
        } else {
            node.setAttribute(key, value === true ? '' : String(value));
        }
    });
    children.forEach((child) => node.append(child));
    return node;
};

/**
 * SVG element.
 *
 * @param {string} tag
 * @param {Object} [attrs]
 * @returns {SVGElement}
 */
export const svg = (tag, attrs = {}) => {
    const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
    Object.entries(attrs).forEach(([key, value]) => {
        if (key === 'text') {
            node.textContent = String(value);
        } else {
            node.setAttribute(key, String(value));
        }
    });
    return node;
};

/**
 * Calls one web service function.
 *
 * @param {string} methodname
 * @param {Object} args
 * @returns {Promise<Object>}
 */
export const call = (methodname, args) => Promise.resolve(Ajax.call([{methodname, args}])[0]);

/**
 * Loads plugin strings into an object keyed by id.
 *
 * @param {string[]} keys
 * @returns {Promise<Object>}
 */
export const strings = async(keys) => {
    const values = await getStrings(keys.map((key) => ({key, component: 'local_aibridge'})));
    const out = {};
    keys.forEach((key, i) => {
        out[key] = values[i];
    });
    return out;
};

/**
 * Replaces {$a} or {$a->name} placeholders.
 *
 * @param {string} text
 * @param {*} a
 * @returns {string}
 */
export const fill = (text, a) => String(text).replace(/\{\$a(?:->(\w+))?\}/g, (m, name) =>
    String(name ? (a && a[name] !== undefined ? a[name] : '') : a));

/**
 * Formats a share as a percentage.
 *
 * @param {number|null} value 0..1.
 * @returns {string}
 */
export const percent = (value) => (value === null || value === undefined) ? '–' : Math.round(value * 100) + ' %';

/**
 * Formats a number for the current locale.
 *
 * @param {number} value
 * @param {number} [digits]
 * @returns {string}
 */
export const num = (value, digits = 0) => (value === null || value === undefined) ? '–'
    : Number(value).toLocaleString(document.documentElement.lang || undefined,
        {maximumFractionDigits: digits, minimumFractionDigits: digits});

/**
 * An empty-state paragraph.
 *
 * @param {string} text
 * @returns {HTMLElement}
 */
export const empty = (text) => el('p', {'class': 'text-body-secondary mb-0', text});
