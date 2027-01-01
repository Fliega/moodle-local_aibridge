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

namespace local_aibridge\cache;

use local_aibridge\local\config;

/**
 * Cache of model answers, by exact prompt and by meaning.
 *
 * Exact hits come from MUC, so a hundred students asking the same tutor question hit memory, not the model.
 * On a miss, and when the backend has embeddings, the newest answers of the same context and purpose are
 * compared by cosine similarity; a close enough question reuses its answer when the rest of the prompt is
 * the same. Only scrubbed prompts are stored.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class semantic_cache {
    /** @var int How many recent entries a semantic lookup compares. Bounded so a lookup stays cheap. */
    public const CANDIDATES = 200;

    /** @var string[] Purposes whose answers may be shared between users. Drafts for one person are never cached. */
    public const CACHEABLE = ['tutor', 'hint', 'summary', 'quiz_xml', 'gift', 'rubric', 'distractors', 'nl_query'];

    /**
     * Normalises a prompt so whitespace and case do not split the cache.
     *
     * @param string $prompt
     * @return string
     */
    public static function normalise(string $prompt): string {
        return trim(preg_replace('/\s+/u', ' ', \core_text::strtolower($prompt)));
    }

    /**
     * Key of a prompt.
     *
     * @param string $purpose
     * @param string $mode
     * @param string $model
     * @param int $contextid
     * @param string $prompt Scrubbed prompt.
     * @return string
     */
    public static function hash(string $purpose, string $mode, string $model, int $contextid, string $prompt): string {
        return hash('sha256', implode("\x1f", [$purpose, $mode, $model, $contextid, self::normalise($prompt)]));
    }

    /**
     * Whether answers of a purpose may be cached at all.
     *
     * @param string $purpose
     * @return bool
     */
    public static function enabled_for(string $purpose): bool {
        return config::bool('semanticcache') && in_array($purpose, self::CACHEABLE, true);
    }

    /**
     * Exact lookup.
     *
     * @param string $hash
     * @return string|null
     */
    public static function get(string $hash): ?string {
        global $DB;
        $muc = \cache::make('local_aibridge', 'semantic');
        $hit = $muc->get($hash);
        if ($hit !== false) {
            return (string)$hit;
        }
        $record = $DB->get_record('local_aibridge_cache', ['hash' => $hash], 'id, response', IGNORE_MULTIPLE);
        if (!$record) {
            return null;
        }
        $DB->execute('UPDATE {local_aibridge_cache} SET hits = hits + 1, timeused = ? WHERE id = ?', [time(), $record->id]);
        $muc->set($hash, $record->response);
        return (string)$record->response;
    }

    /**
     * Lookup by meaning. Only the question may differ. The rest of the prompt, such as the page it is about, has to be the
     * same, and so do numbers and signs: "p<0.05" and "p>0.05" are nearly the same for an embedding model.
     *
     * @param int $contextid
     * @param string $purpose
     * @param string $model
     * @param float[] $vector Embedding of the scrubbed question.
     * @param string $prompt Scrubbed prompt.
     * @param string $question Scrubbed question, a part of the prompt.
     * @return array{response: string, similarity: float}|null
     */
    public static function nearest(
        int $contextid,
        string $purpose,
        string $model,
        array $vector,
        string $prompt,
        string $question
    ): ?array {
        global $DB;
        $prompt = self::normalise($prompt);
        $question = self::normalise($question);
        $position = $question === '' ? false : strrpos($prompt, $question);
        if ($position === false) {
            return null;
        }
        $before = substr($prompt, 0, $position);
        $after = substr($prompt, $position + strlen($question));
        $threshold = config::float('similarity');
        $rows = $DB->get_records_select(
            'local_aibridge_cache',
            'contextid = ? AND purpose = ? AND model = ? AND embedding IS NOT NULL',
            [$contextid, $purpose, $model],
            'timeused DESC',
            'id, prompt, embedding, response',
            0,
            self::CANDIDATES
        );
        $best = null;
        foreach ($rows as $row) {
            $asked = (string)$row->prompt;
            if (!str_starts_with($asked, $before) || !str_ends_with($asked, $after)) {
                continue;
            }
            $asked = substr($asked, strlen($before), strlen($asked) - strlen($before) - strlen($after));
            if (self::figures($asked) !== self::figures($question)) {
                continue;
            }
            $other = json_decode((string)$row->embedding, true);
            if (!is_array($other) || count($other) !== count($vector)) {
                continue;
            }
            $score = self::cosine($vector, $other);
            if ($score >= $threshold && (!$best || $score > $best['similarity'])) {
                $best = ['id' => (int)$row->id, 'response' => (string)$row->response, 'similarity' => $score];
            }
        }
        if ($best) {
            $DB->execute('UPDATE {local_aibridge_cache} SET hits = hits + 1, timeused = ? WHERE id = ?', [time(), $best['id']]);
            unset($best['id']);
        }
        return $best;
    }

    /**
     * Numbers and signs of a question, in their order.
     *
     * @param string $question
     * @return string[]
     */
    private static function figures(string $question): array {
        preg_match_all('/\d+(?:[.,]\d+)*|[<>=≤≥≠±+*\/^%−]|(?<=\s)-(?=[\s\d])/u', $question, $matches);
        return $matches[0];
    }

    /**
     * Forgets an answer that turned out to be unusable, so that the next attempt gets a new one.
     *
     * @param string $hash
     * @return void
     */
    public static function forget(string $hash): void {
        global $DB;
        $DB->delete_records('local_aibridge_cache', ['hash' => $hash]);
        \cache::make('local_aibridge', 'semantic')->delete($hash);
    }

    /**
     * Forgets all answers of a context, for example when the data of a course has to be deleted.
     *
     * @param int $contextid
     * @return void
     */
    public static function forget_context(int $contextid): void {
        global $DB;
        $hashes = $DB->get_fieldset_select('local_aibridge_cache', 'hash', 'contextid = ?', [$contextid]);
        $DB->delete_records('local_aibridge_cache', ['contextid' => $contextid]);
        \cache::make('local_aibridge', 'semantic')->delete_many($hashes);
    }

    /**
     * Stores an answer.
     *
     * @param string $hash
     * @param int $contextid
     * @param string $purpose
     * @param string $model
     * @param string $prompt Scrubbed prompt.
     * @param string $response Scrubbed response, before rehydration.
     * @param float[]|null $vector
     * @return void
     */
    public static function put(
        string $hash,
        int $contextid,
        string $purpose,
        string $model,
        string $prompt,
        string $response,
        ?array $vector
    ): void {
        global $DB;
        $now = time();
        if (!$DB->record_exists('local_aibridge_cache', ['hash' => $hash])) {
            $DB->insert_record('local_aibridge_cache', (object)[
                'hash' => $hash, 'contextid' => $contextid, 'purpose' => \core_text::substr($purpose, 0, 30),
                'model' => \core_text::substr($model, 0, 100), 'prompt' => self::normalise($prompt),
                'embedding' => $vector ? json_encode(array_map(static fn($v) => round((float)$v, 6), $vector)) : null,
                'response' => $response, 'hits' => 0, 'timecreated' => $now, 'timeused' => $now,
            ]);
        }
        \cache::make('local_aibridge', 'semantic')->set($hash, $response);
    }

    /**
     * Cosine similarity.
     *
     * @param float[] $a
     * @param float[] $b
     * @return float
     */
    public static function cosine(array $a, array $b): float {
        $dot = $na = $nb = 0.0;
        foreach ($a as $i => $value) {
            $other = (float)($b[$i] ?? 0);
            $dot += $value * $other;
            $na += $value * $value;
            $nb += $other * $other;
        }
        return $na > 0 && $nb > 0 ? $dot / sqrt($na * $nb) : 0.0;
    }

    /**
     * Removes entries not used for a number of days and empties MUC.
     *
     * @param int $days
     * @return int Removed rows.
     */
    public static function purge(int $days): int {
        global $DB;
        $cutoff = time() - $days * DAYSECS;
        $count = $DB->count_records_select('local_aibridge_cache', 'timeused < ?', [$cutoff]);
        $DB->delete_records_select('local_aibridge_cache', 'timeused < ?', [$cutoff]);
        if ($count) {
            \cache::make('local_aibridge', 'semantic')->purge();
        }
        return $count;
    }
}
