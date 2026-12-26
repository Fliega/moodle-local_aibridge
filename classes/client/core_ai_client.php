<?php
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

declare(strict_types=1);

namespace local_aibridge\client;

/**
 * Backend that uses Moodle's own AI subsystem and whichever provider the site configured there.
 *
 * Moodle's generate_text action has no chat roles or JSON mode, so the request is flattened into one prompt.
 * The call is made as the requesting user, so the logging of core names that person. Core does not check here whether
 * they accepted the AI policy; the router does, see {@see \local_aibridge\local\policy}.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class core_ai_client implements client_interface {
    /**
     * Name.
     *
     * @return string
     */
    public function name(): string {
        return 'core_ai';
    }

    /**
     * Generates text through core AI.
     *
     * @param request $request
     * @param string $model Ignored; core AI chooses its provider's model.
     * @return response
     */
    public function complete(request $request, string $model): response {
        global $USER;
        $prompt = $request->flatten();
        if ($request->json) {
            $prompt .= "\n\nAnswer with one JSON object only, without explanations.";
        }
        $start = microtime(true);
        $action = new \core_ai\aiactions\generate_text(
            $request->contextid ?: \context_system::instance()->id,
            (int)$USER->id,
            $prompt
        );
        // The AI subsystem has no time limit of its own: a server that never answers would hold the page or the task for ever.
        $client = \core\di::get(\core\http_client::class);
        \core\di::set(\core\http_client::class, new \core\http_client(['timeout' => $request->timeout()]));
        try {
            $result = \core\di::get(\core_ai\manager::class)->process_action($action);
        } finally {
            \core\di::set(\core\http_client::class, $client);
        }
        if (!$result->get_success()) {
            throw new \moodle_exception('errorcoreai', 'local_aibridge', '', $result->get_errormessage());
        }
        $data = $result->get_response_data();
        return new response(
            (string)($data['generatedcontent'] ?? ''),
            $this->name(),
            (string)($data['model'] ?? 'core_ai'),
            (int)($data['prompttokens'] ?? 0),
            (int)($data['completiontokens'] ?? 0),
            (int)round((microtime(true) - $start) * 1000)
        );
    }

    /**
     * Core AI has no embeddings action.
     *
     * @param string[] $texts
     * @return array|null
     */
    public function embed(array $texts): ?array {
        return null;
    }

    /**
     * Whether a core provider can generate text.
     *
     * @return array
     */
    public function health(): array {
        $available = \core\di::get(\core_ai\manager::class)->is_action_available(\core_ai\aiactions\generate_text::class);
        $message = get_string($available ? 'health_coreai_ok' : 'health_coreai_none', 'local_aibridge');
        return ['ok' => $available, 'message' => $message];
    }
}
