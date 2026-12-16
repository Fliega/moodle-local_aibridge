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
 * Module worker for local_aibridge/webgpu_bridge: loads the admin-hosted Transformers.js build and embeds text.
 *
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

let extractor = null;

self.addEventListener('message', async(e) => {
    const {id, type} = e.data;
    try {
        if (type === 'init') {
            const origin = self.location.origin;
            // Only a library on this Moodle site is accepted.
            if (new URL(e.data.library).origin !== origin) {
                throw new Error('library must be hosted on this site');
            }
            const lib = await import(e.data.library);
            lib.env.allowRemoteModels = false;
            lib.env.localModelPath = new URL('./models/', e.data.library).toString();
            extractor = await lib.pipeline('feature-extraction', e.data.model, {device: 'webgpu'});
            self.postMessage({id, vectors: []});
            return;
        }
        if (type === 'embed') {
            if (!extractor) {
                throw new Error('not initialised');
            }
            const output = await extractor(e.data.texts, {pooling: 'mean', normalize: true});
            self.postMessage({id, vectors: output.tolist()});
        }
    } catch (err) {
        self.postMessage({id, error: String(err && err.message ? err.message : err)});
    }
});
