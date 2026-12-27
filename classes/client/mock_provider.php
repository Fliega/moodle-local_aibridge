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

use local_aibridge\local\plain;

/**
 * Deterministic backend for development, demos and CI, without any model or GPU.
 *
 * Answers are built from the prompt itself: questions come from sentences of the supplied source text, so a
 * generated quiz about a page is about that page. The same prompt always gives the same answer. Prompts follow
 * the markers written by \local_aibridge\local\prompts (SOURCE, COUNT, QUESTION, ANSWER, DISTRACTORS).
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mock_provider implements client_interface {
    /** @var int Simulated latency in ms, reported in audits. */
    private const LATENCY = 40;

    /**
     * Name.
     *
     * @return string
     */
    public function name(): string {
        return 'mock';
    }

    /**
     * Builds an answer for the purpose of the request.
     *
     * @param request $request
     * @param string $model
     * @return response
     */
    public function complete(request $request, string $model): response {
        $prompt = $request->flatten();
        $text = match ($request->purpose) {
            'quiz_xml' => $this->quiz_xml($prompt),
            'gift' => $this->gift($prompt),
            'rubric' => $this->rubric($prompt),
            'distractors' => $this->distractors($prompt),
            'nudge' => $this->nudge($prompt),
            'nl_query' => $this->nl_query($prompt),
            default => $this->summary($prompt),
        };
        return new response(
            $text,
            $this->name(),
            'mock-' . $request->tier,
            (int)ceil(strlen($prompt) / 4),
            (int)ceil(strlen($text) / 4),
            self::LATENCY
        );
    }

    /**
     * Value of a "KEY: value" line in the prompt.
     *
     * @param string $prompt
     * @param string $key
     * @param string $default
     * @return string
     */
    private static function field(string $prompt, string $key, string $default = ''): string {
        return preg_match('/^' . preg_quote($key, '/') . ':\s*(.+)$/mi', $prompt, $m) ? trim($m[1]) : $default;
    }

    /**
     * Sentences of the SOURCE block that make reasonable questions.
     *
     * @param string $prompt
     * @return array<int, array{sentence: string, term: string}>
     */
    private static function facts(string $prompt): array {
        $source = preg_match('/<<<SOURCE\s*(.*?)\s*SOURCE>>>/s', $prompt, $m) ? $m[1] : $prompt;
        $facts = [];
        foreach (preg_split('/(?<=[.!?])\s+/u', plain::strip($source)) ?: [] as $sentence) {
            $sentence = trim(preg_replace('/\s+/u', ' ', $sentence) ?? '');
            $words = preg_split('/\s+/u', $sentence) ?: [];
            if (count($words) < 6 || count($words) > 45) {
                continue;
            }
            // The key term: the longest word of at least 5 letters, preferring capitalised terms.
            $best = '';
            foreach ($words as $word) {
                $clean = trim($word, " \t\n\r\0\x0B.,;:!?()[]\"'");
                $score = \core_text::strlen($clean) + (preg_match('/^\p{Lu}/u', $clean) ? 3 : 0);
                $bestscore = \core_text::strlen($best) + (preg_match('/^\p{Lu}/u', $best) ? 3 : 0);
                if (\core_text::strlen($clean) >= 5 && $score > $bestscore) {
                    $best = $clean;
                }
            }
            if ($best !== '') {
                $facts[] = ['sentence' => $sentence, 'term' => $best];
            }
        }
        return $facts;
    }

    /**
     * Multiple choice questions as Moodle XML.
     *
     * @param string $prompt
     * @return string
     */
    private function quiz_xml(string $prompt): string {
        $count = max(1, min(20, (int)self::field($prompt, 'COUNT', '3')));
        $facts = self::facts($prompt);
        $terms = array_values(array_unique(array_column($facts, 'term')));
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<quiz>\n";
        foreach (array_slice($facts, 0, $count) as $i => $fact) {
            $stem = str_replace($fact['term'], '_____', $fact['sentence']);
            $wrong = array_values(array_diff($terms, [$fact['term']]));
            $wrong = array_slice(array_merge($wrong, ['None of the above', 'Not stated in the source', 'All of these']), 0, 3);
            $xml .= '  <question type="multichoice">' . "\n" .
                '    <name><text>' . s('Q' . ($i + 1) . ': ' . $fact['term']) . "</text></name>\n" .
                '    <questiontext format="html"><text><![CDATA[<p>Which term completes the statement?</p><p>' .
                htmlspecialchars($stem) . "</p>]]></text></questiontext>\n" .
                "    <defaultgrade>1</defaultgrade>\n    <single>true</single>\n    <shuffleanswers>true</shuffleanswers>\n" .
                '    <answer fraction="100"><text>' . htmlspecialchars($fact['term']) .
                '</text><feedback><text>Correct, as stated in the source.</text></feedback></answer>' . "\n";
            foreach ($wrong as $option) {
                $xml .= '    <answer fraction="0"><text>' . htmlspecialchars($option) . "</text></answer>\n";
            }
            $xml .= "  </question>\n";
        }
        return $xml . '</quiz>';
    }

    /**
     * The same questions in GIFT.
     *
     * @param string $prompt
     * @return string
     */
    private function gift(string $prompt): string {
        $count = max(1, min(20, (int)self::field($prompt, 'COUNT', '3')));
        $facts = self::facts($prompt);
        $terms = array_values(array_unique(array_column($facts, 'term')));
        $escape = static fn(string $t) => addcslashes($t, '~=#{}:');
        $out = [];
        foreach (array_slice($facts, 0, $count) as $i => $fact) {
            $stem = str_replace($fact['term'], '_____', $fact['sentence']);
            $options = '=' . $escape($fact['term']);
            foreach (array_slice(array_values(array_diff($terms, [$fact['term']])), 0, 3) as $wrong) {
                $options .= ' ~' . $escape($wrong);
            }
            $out[] = '::Q' . ($i + 1) . '::' . $escape($stem) . ' {' . $options . '}';
        }
        return implode("\n\n", $out);
    }

    /**
     * A four-criterion rubric as JSON.
     *
     * @param string $prompt
     * @return string
     */
    private function rubric(string $prompt): string {
        $topic = self::field($prompt, 'TOPIC', 'the assignment');
        $criteria = [];
        foreach (['Accuracy of content', 'Structure and argument', 'Use of sources', 'Presentation'] as $name) {
            $criteria[] = ['description' => $name . ' (' . $topic . ')', 'levels' => [
                ['definition' => 'Missing or largely incorrect', 'score' => 0],
                ['definition' => 'Partly meets the expectation', 'score' => 2],
                ['definition' => 'Meets the expectation', 'score' => 4],
                ['definition' => 'Exceeds the expectation with insight', 'score' => 5],
            ]];
        }
        return json_encode(['criteria' => $criteria], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Improved distractors as JSON.
     *
     * @param string $prompt
     * @return string
     */
    private function distractors(string $prompt): string {
        $answer = self::field($prompt, 'ANSWER', 'the correct answer');
        $weak = array_filter(array_map('trim', explode('|', self::field($prompt, 'WEAK'))));
        $improved = [];
        foreach (array_values($weak) ?: ['option'] as $i => $old) {
            $improved[] = ['replaces' => $old, 'text' => 'A plausible misconception about ' . $answer . ' (' . ($i + 1) . ')',
                'rationale' => 'Targets a common error so it attracts students who have not mastered the concept.'];
        }
        return json_encode(['distractors' => $improved], JSON_UNESCAPED_UNICODE);
    }

    /**
     * A short check-in message that keeps the learner token.
     *
     * @param string $prompt
     * @return string
     */
    private function nudge(string $prompt): string {
        $name = preg_match('/\[STUDENT_\d+\]/', $prompt, $m) ? $m[0] : 'there';
        $course = self::field($prompt, 'COURSE', 'the course');
        return "Hi {$name},\n\nI noticed you have been less active in {$course} over the last days. " .
            "Is everything going well? If something is in the way, reply to this message or come to my office hours - " .
            "we can find a plan for the next steps together.\n\nBest regards";
    }

    /**
     * A query spec for the analytics AST, chosen from keywords of the question.
     *
     * @param string $prompt
     * @return string
     */
    private function nl_query(string $prompt): string {
        $question = strtolower(self::field($prompt, 'QUESTION', ''));
        $metric = str_contains($question, 'quiz') ? 'quiz_attempts' : (str_contains($question, 'submission') ? 'submissions'
            : (str_contains($question, 'active') || str_contains($question, 'learner') ? 'active_learners' : 'events'));
        $days = preg_match('/(\d+)\s*(day|week)/', $question, $m) ? (int)$m[1] * ($m[2] === 'week' ? 7 : 1) : 28;
        $spec = ['metric' => $metric, 'groupby' => str_contains($question, 'hour') ? 'hourofday'
            : (str_contains($question, 'day') && !str_contains($question, 'days') ? 'dayofweek' : 'course'),
            'window' => ['days' => min(365, $days)], 'filters' => [], 'order' => 'desc', 'limit' => 10];
        if (preg_match('/drop|declin|fell|decrease/', $question)) {
            $spec['compare'] = 'previous_window';
        }
        return json_encode($spec);
    }

    /**
     * A short summary: the first sentences of the source.
     *
     * @param string $prompt
     * @return string
     */
    private function summary(string $prompt): string {
        $facts = self::facts($prompt);
        return $facts ? implode(' ', array_slice(array_column($facts, 'sentence'), 0, 3)) : 'No source text was provided.';
    }

    /**
     * Deterministic pseudo-embeddings: hashed bag of words, normalised. Good enough to test similarity logic.
     *
     * @param string[] $texts
     * @return array
     */
    public function embed(array $texts): ?array {
        $vectors = [];
        foreach ($texts as $text) {
            $vector = array_fill(0, 64, 0.0);
            foreach (preg_split('/\W+/u', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $vector[crc32($word) % 64] += 1.0;
            }
            $norm = sqrt(array_sum(array_map(static fn($v) => $v * $v, $vector))) ?: 1.0;
            $vectors[] = array_map(static fn($v) => $v / $norm, $vector);
        }
        return $vectors;
    }

    /**
     * Always healthy.
     *
     * @return array
     */
    public function health(): array {
        return ['ok' => true, 'message' => get_string('health_mock', 'local_aibridge')];
    }
}
