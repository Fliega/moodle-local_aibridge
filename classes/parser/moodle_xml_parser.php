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

namespace local_aibridge\parser;

/**
 * Validates and repairs Moodle XML quiz output, and writes it out canonically.
 *
 * Accepts what models actually produce: XML in code fences or with prose around it, unescaped ampersands,
 * missing closing tags, or JSON instead of XML. The questions are read into a neutral structure, checked
 * (text present, at least two options, a correct answer, fractions that add up) and written again as clean
 * Moodle XML. What cannot be repaired is reported per question rather than imported half-broken.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class moodle_xml_parser {
    /** @var string[] Question types this parser writes. */
    public const TYPES = ['multichoice', 'truefalse', 'shortanswer', 'essay'];

    /**
     * Parses model output.
     *
     * @param string $text
     * @return array{questions: array, errors: string[], repaired: bool}
     */
    public static function parse(string $text): array {
        $repaired = false;
        $questions = [];
        $errors = [];
        $xml = self::extract($text, $repaired);
        if ($xml !== null) {
            foreach (self::read_xml($xml, $repaired) as $raw) {
                [$question, $error] = self::validate($raw);
                if ($question) {
                    $questions[] = $question;
                } else {
                    $errors[] = $error;
                }
            }
        } else {
            $data = json_repair::decode($text, $jsonrepaired);
            $repaired = true;
            foreach ((array)($data['questions'] ?? $data ?? []) as $raw) {
                [$question, $error] = is_array($raw) ? self::validate(self::from_json($raw))
                    : [null, get_string('problemitem', 'local_aibridge')];
                if ($question) {
                    $questions[] = $question;
                } else {
                    $errors[] = $error;
                }
            }
        }
        return ['questions' => $questions, 'errors' => $errors, 'repaired' => $repaired];
    }

    /**
     * The XML part of the text, wrapped in <quiz> if needed.
     *
     * @param string $text
     * @param bool $repaired
     * @return string|null
     */
    private static function extract(string $text, bool &$repaired): ?string {
        if (preg_match('/\x60{3}(?:xml)?\s*(.*?)\x60{3}/is', $text, $m)) {
            $text = $m[1];
            $repaired = true;
        }
        $start = stripos($text, '<quiz');
        if ($start === false) {
            $start = stripos($text, '<question');
            if ($start === false) {
                return null;
            }
            $end = strripos($text, '</question>');
            $text = '<quiz>' . substr($text, $start, $end === false ? null : $end + 11 - $start) . '</quiz>';
            $repaired = true;
        } else {
            $end = strripos($text, '</quiz>');
            $text = substr($text, $start, $end === false ? null : $end + 7 - $start);
            if ($end === false) {
                $text .= '</quiz>';
                $repaired = true;
            }
        }
        // Escape ampersands that do not start an entity.
        $fixed = preg_replace('/&(?!(?:[a-zA-Z]+|#\d+|#x[0-9a-fA-F]+);)/', '&amp;', $text) ?? $text;
        if ($fixed !== $text) {
            $repaired = true;
        }
        return $fixed;
    }

    /**
     * Reads <question> elements, recovering from broken markup.
     *
     * @param string $xml
     * @param bool $repaired
     * @return array
     */
    private static function read_xml(string $xml, bool &$repaired): array {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // NONET: never fetch external entities or DTDs. RECOVER: accept unclosed tags, as browsers would.
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA)) {
            $doc = new \DOMDocument();
            $doc->recover = true;
            $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING);
            $repaired = true;
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $out = [];
        foreach ($doc->getElementsByTagName('question') as $node) {
            $type = strtolower($node->getAttribute('type') ?: 'multichoice');
            if ($type === 'category') {
                continue;
            }
            $answers = [];
            foreach ($node->getElementsByTagName('answer') as $answer) {
                $answers[] = [
                    'text' => self::text($answer),
                    'fraction' => (float)($answer->getAttribute('fraction') ?: 0),
                    'feedback' => self::child_text($answer, 'feedback'),
                ];
            }
            $out[] = [
                'type' => $type,
                'name' => self::child_text($node, 'name'),
                'questiontext' => self::child_text($node, 'questiontext'),
                'generalfeedback' => self::child_text($node, 'generalfeedback'),
                'single' => strtolower(self::direct_value($node, 'single') ?: 'true') !== 'false',
                'answers' => $answers,
            ];
        }
        return $out;
    }

    /**
     * Text of the <text> child of a named child element.
     *
     * @param \DOMElement $node
     * @param string $name
     * @return string
     */
    private static function child_text(\DOMElement $node, string $name): string {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->tagName === $name) {
                return self::text($child);
            }
        }
        return '';
    }

    /**
     * Text content of an element's <text> child, or of the element itself.
     *
     * @param \DOMElement $node
     * @return string
     */
    private static function text(\DOMElement $node): string {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->tagName === 'text') {
                return trim($child->textContent);
            }
        }
        $copy = $node->cloneNode(true);
        foreach (iterator_to_array($copy->getElementsByTagName('feedback')) as $feedback) {
            $feedback->parentNode->removeChild($feedback);
        }
        return trim($copy->textContent);
    }

    /**
     * Value of a simple child element.
     *
     * @param \DOMElement $node
     * @param string $name
     * @return string
     */
    private static function direct_value(\DOMElement $node, string $name): string {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->tagName === $name) {
                return trim($child->textContent);
            }
        }
        return '';
    }

    /**
     * A question given as JSON by the model.
     *
     * @param array $raw
     * @return array
     */
    public static function from_json(array $raw): array {
        $answers = [];
        $correct = $raw['correct'] ?? $raw['answer'] ?? null;
        $correct = is_string($correct) ? trim($correct) : $correct;
        foreach ((array)($raw['options'] ?? $raw['answers'] ?? $raw['choices'] ?? []) as $key => $option) {
            $text = json_repair::text(is_array($option) ? $option['text'] ?? '' : $option);
            $fraction = is_array($option) && isset($option['fraction']) ? (float)$option['fraction']
                : ((is_array($option) && !empty($option['correct'])) || $text === $correct || $key === $correct ? 100.0 : 0.0);
            $feedback = is_array($option) ? json_repair::text($option['feedback'] ?? '') : '';
            $answers[] = ['text' => $text, 'fraction' => $fraction, 'feedback' => $feedback];
        }
        return [
            'type' => strtolower(json_repair::text($raw['type'] ?? 'multichoice')),
            'name' => json_repair::text($raw['name'] ?? ''),
            'questiontext' => json_repair::text($raw['question'] ?? $raw['questiontext'] ?? $raw['stem'] ?? ''),
            'generalfeedback' => json_repair::text($raw['feedback'] ?? $raw['explanation'] ?? ''),
            'single' => !isset($raw['single']) || (bool)$raw['single'],
            'answers' => $answers,
        ];
    }

    /**
     * Checks and normalises one question.
     *
     * @param array $q
     * @return array{0: array|null, 1: string} The question or null, and an error.
     */
    public static function validate(array $q): array {
        $q['type'] = in_array($q['type'], self::TYPES, true) ? $q['type'] : 'multichoice';
        $q['questiontext'] = trim($q['questiontext']);
        if ($q['questiontext'] === '') {
            return [null, get_string('problemnotext', 'local_aibridge')];
        }
        $q['name'] = trim($q['name']) !== '' ? \core_text::substr(trim($q['name']), 0, 255)
            : \core_text::substr(\local_aibridge\local\plain::strip($q['questiontext']), 0, 60);
        $q['answers'] = array_values(array_filter($q['answers'], static fn($a) => trim($a['text']) !== ''));
        switch ($q['type']) {
            case 'multichoice':
                $seen = [];
                $q['answers'] = array_values(array_filter($q['answers'], static function ($a) use (&$seen) {
                    $key = \core_text::strtolower(trim($a['text']));
                    if (isset($seen[$key])) {
                        return false;
                    }
                    return $seen[$key] = true;
                }));
                if (count($q['answers']) < 2) {
                    return [null, get_string('problemfewoptions', 'local_aibridge', $q['name'])];
                }
                $positive = array_sum(array_map(static fn($a) => max(0, $a['fraction']), $q['answers']));
                $correct = count(array_filter($q['answers'], static fn($a) => $a['fraction'] > 0));
                if ($correct === 0) {
                    return [null, get_string('problemnocorrect', 'local_aibridge', $q['name'])];
                }
                $q['single'] = $correct === 1;
                // Scale positive fractions so they add up to 100, as Moodle requires.
                foreach ($q['answers'] as &$answer) {
                    $answer['fraction'] = $answer['fraction'] > 0 ? round($answer['fraction'] * 100 / $positive, 5)
                        : ($q['single'] ? 0.0 : max(-100.0, $answer['fraction']));
                }
                unset($answer);
                break;
            case 'truefalse':
                $truth = null;
                foreach ($q['answers'] as $answer) {
                    if ($answer['fraction'] > 0) {
                        $truth = in_array(\core_text::strtolower($answer['text']), ['true', 'wahr', 'richtig', 'yes'], true);
                    }
                }
                if ($truth === null) {
                    return [null, get_string('problemnotruth', 'local_aibridge', $q['name'])];
                }
                $q['answers'] = [['text' => 'true', 'fraction' => $truth ? 100.0 : 0.0, 'feedback' => ''],
                    ['text' => 'false', 'fraction' => $truth ? 0.0 : 100.0, 'feedback' => '']];
                break;
            case 'shortanswer':
                $q['answers'] = array_values(array_filter($q['answers'], static fn($a) => $a['fraction'] > 0));
                if (!$q['answers']) {
                    return [null, get_string('problemnoaccepted', 'local_aibridge', $q['name'])];
                }
                break;
            case 'essay':
                $q['answers'] = [];
                break;
        }
        return [$q, ''];
    }

    /**
     * Writes questions as Moodle XML.
     *
     * @param array $questions From {@see self::parse()}.
     * @param string $category Optional category path.
     * @return string
     */
    public static function write(array $questions, string $category = ''): string {
        $cdata = static fn(string $t) => '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $t) . ']]>';
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<quiz>\n";
        if ($category !== '') {
            $xml .= "  <question type=\"category\"><category><text>" . htmlspecialchars($category, ENT_XML1) .
                "</text></category></question>\n";
        }
        foreach ($questions as $q) {
            $xml .= '  <question type="' . $q['type'] . "\">\n" .
                '    <name><text>' . htmlspecialchars($q['name'], ENT_XML1) . "</text></name>\n" .
                '    <questiontext format="html"><text>' . $cdata(self::html($q['questiontext'])) . "</text></questiontext>\n" .
                '    <generalfeedback format="html"><text>' . $cdata(self::html($q['generalfeedback'])) .
                "</text></generalfeedback>\n    <defaultgrade>1</defaultgrade>\n";
            if ($q['type'] === 'multichoice') {
                $xml .= '    <single>' . ($q['single'] ? 'true' : 'false') . "</single>\n" .
                    "    <shuffleanswers>true</shuffleanswers>\n" .
                    "    <answernumbering>abc</answernumbering>\n";
            }
            if ($q['type'] === 'essay') {
                $xml .= "    <responseformat>editor</responseformat>\n    <responserequired>1</responserequired>\n";
            }
            foreach ($q['answers'] as $answer) {
                // Short answers are plain text, the options of a choice are HTML.
                $value = $q['type'] === 'multichoice' ? self::safe($answer['text']) : $answer['text'];
                $xml .= '    <answer fraction="' . rtrim(rtrim(number_format($answer['fraction'], 5, '.', ''), '0'), '.') .
                    '" format="html"><text>' . $cdata($value) . '</text><feedback format="html"><text>' .
                    $cdata(self::safe($answer['feedback'])) . "</text></feedback></answer>\n";
            }
            $xml .= "  </question>\n";
        }
        return $xml . '</quiz>';
    }

    /**
     * HTML without scripts. The question bank shows texts uncleaned, and the source of a draft can be a forum of learners.
     *
     * @param string $text
     * @return string
     */
    private static function safe(string $text): string {
        return clean_text(\local_aibridge\local\plain::escape($text), FORMAT_HTML);
    }

    /**
     * Wraps plain text in a paragraph; keeps HTML.
     *
     * @param string $text
     * @return string
     */
    private static function html(string $text): string {
        if ($text === '') {
            return '';
        }
        $html = self::safe($text);
        return $text === \local_aibridge\local\plain::strip($text) ? '<p>' . $html . '</p>' : $html;
    }
}
