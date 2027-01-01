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

namespace local_aibridge;

use local_aibridge\guardrails\modes;
use local_aibridge\local\plain;
use local_aibridge\parser\distractor_parser;
use local_aibridge\parser\gift_parser;
use local_aibridge\parser\json_repair;
use local_aibridge\parser\moodle_xml_parser;
use local_aibridge\parser\rubric_parser;

/**
 * Tests of the output repair parsers.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\parser\json_repair
 * @covers     \local_aibridge\parser\gift_parser
 * @covers     \local_aibridge\parser\moodle_xml_parser
 * @covers     \local_aibridge\parser\rubric_parser
 * @covers     \local_aibridge\parser\distractor_parser
 * @covers     \local_aibridge\local\plain
 * @covers     \local_aibridge\guardrails\modes
 * @covers     \local_aibridge\client\mock_provider
 */
final class parser_test extends \advanced_testcase {
    /**
     * Broken JSON as small models write it.
     *
     * @return array
     */
    public static function json_provider(): array {
        return [
            'fenced, single quotes, trailing commas' => [
                "Sure!\n\x60\x60\x60json\n{'a': [1, 2,], 'b': 'x',}\n\x60\x60\x60",
                ['a' => [1, 2], 'b' => 'x'],
            ],
            'unquoted keys and comments' => ["{a: 1, // first\n b: /* second */ 2}", ['a' => 1, 'b' => 2]],
            'python literals' => ['{"a": None, "b": True, "c": False}', ['a' => null, 'b' => true, 'c' => false]],
            'truncated' => ['{"list": [1, 2, {"x": "y"', ['list' => [1, 2, ['x' => 'y']]]],
            'smart quotes' => ["{\u{201C}a\u{201D}: \u{201C}b\u{201D}}", ['a' => 'b']],
            'url in string survives' => ['{"u": "https://example.com/x"}', ['u' => 'https://example.com/x']],
        ];
    }

    /**
     * JSON repair.
     *
     * @dataProvider json_provider
     * @param string $input
     * @param array $expected
     */
    public function test_json_repair(string $input, array $expected): void {
        $this->assertSame($expected, json_repair::decode($input));
    }

    /**
     * GIFT with the usual mistakes, and the round trip through the writer.
     */
    public function test_gift(): void {
        $text = "Here are your questions:\n\n::Q1::2+2? {=4 ~3 ~5}\n\n" .
            "::Q2::Ohm's law relates\n{\n* voltage, current and resistance\n" .
            "- mass and energy\n}\n\n::Q3::The sky is blue {T}\n\n::Q4::Capital of Switzerland {=Bern =Berne}\n\n" .
            "::Q5::Missing brace {=a ~b\n::Q6::Ratio 1\\:2 {=yes ~no}";
        $result = gift_parser::parse($text);
        $this->assertCount(6, $result['questions']);
        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['repaired']);
        $this->assertSame(
            ['multichoice', 'multichoice', 'truefalse', 'shortanswer', 'multichoice', 'multichoice'],
            array_column($result['questions'], 'type')
        );
        $again = gift_parser::parse(gift_parser::write($result['questions']));
        $this->assertSame(array_column($result['questions'], 'questiontext'), array_column($again['questions'], 'questiontext'));
    }

    /**
     * Questions without braces and blank lines, as a model with seven billion parameters wrote them.
     */
    public function test_gift_without_braces(): void {
        $result = gift_parser::parse("::Mean::The mean is \\=the sum divided by the count \\~the middle \\~the most frequent\n" .
            "::Test::Is x = 3 & n<30 a small sample? =yes ~no\n::Note::A text without options");
        $this->assertSame(['Mean', 'Test'], array_column($result['questions'], 'name'));
        $this->assertSame('The mean is', $result['questions'][0]['questiontext']);
        $this->assertSame(
            ['the sum divided by the count', 'the middle', 'the most frequent'],
            array_column($result['questions'][0]['answers'], 'text')
        );
        $this->assertSame([100.0, 0.0, 0.0], array_column($result['questions'][0]['answers'], 'fraction'));
        $this->assertSame('Is x = 3 & n<30 a small sample?', $result['questions'][1]['questiontext']);
    }

    /**
     * Moodle XML repair and validation.
     */
    public function test_moodle_xml(): void {
        $text = "\x60\x60\x60xml\n<question type=\"multichoice\"><name><text>R & D</text></name><questiontext><text>Which?</text>" .
            "</questiontext><answer fraction=\"100\"><text>A</text></answer><answer fraction=\"0\"><text>B</text></answer>" .
            "<answer fraction=\"0\"><text>a</text></answer></question>\n<question type=\"multichoice\"><questiontext><text>" .
            "No correct</text></questiontext><answer fraction=\"0\"><text>x</text></answer><answer fraction=\"0\">" .
            "<text>y</text></answer></question>\n\x60\x60\x60";
        $result = moodle_xml_parser::parse($text);
        $this->assertCount(1, $result['questions']);
        $this->assertCount(2, $result['questions'][0]['answers'], 'Duplicate option "a" is dropped.');
        $this->assertCount(1, $result['errors']);
        $xml = moodle_xml_parser::write($result['questions'], 'KI-Entwurf');
        $this->assertStringContainsString('<category><text>KI-Entwurf</text></category>', $xml);
        $this->assertCount(1, moodle_xml_parser::parse($xml)['questions']);
    }

    /**
     * Rubric shapes.
     */
    public function test_rubric(): void {
        $result = rubric_parser::parse('{"rubric":{"criteria":[{"criterion":"Clarity","levels":{"0":"Unclear","3":"Clear",' .
            '"1.5":"Partly"}},{"name":"Bad","levels":[{"definition":"only","score":1}]}]}}');
        $this->assertCount(1, $result['criteria']);
        $this->assertSame([0.0, 1.5, 3.0], array_column($result['criteria'][0]['levels'], 'score'));
        $this->assertSame([get_string('problemcriterionlevels', 'local_aibridge', 2)], $result['errors']);
        $this->assertSame(3.0, rubric_parser::max_score($result['criteria']));
        $this->assertArrayHasKey('NEWID0', rubric_parser::to_definition($result['criteria']));
    }

    /**
     * Distractors that repeat an existing option are dropped.
     */
    public function test_distractors(): void {
        $result = distractor_parser::parse('{"distractors":[{"text":"4"},{"text":"8"},{"text":"8"}]}', '4', ['3']);
        $this->assertSame(['8'], array_column($result['distractors'], 'text'));
        $this->assertCount(2, $result['errors']);
    }

    /**
     * Lists and objects in place of texts are left out instead of turning into "Array".
     */
    public function test_unexpected_types(): void {
        $result = rubric_parser::parse('{"criteria":[{"description":["a"],"levels":[{"score":0,"definition":"no"},' .
            '{"score":1,"definition":"yes"}]},{"description":"b","levels":[{"score":0,"definition":["x"]},{"score":1,' .
            '"definition":"yes"},{"score":2,"definition":"full"}]}]}');
        $this->assertSame(['b'], array_column($result['criteria'], 'description'));
        $this->assertCount(2, $result['criteria'][0]['levels']);
        $result = distractor_parser::parse('{"distractors":[{"text":["8"]},{"text":"9","rationale":{"a":1}}]}', '4');
        $this->assertSame(['9'], array_column($result['distractors'], 'text'));
        $this->assertSame('', $result['distractors'][0]['rationale']);
        $json = '{"questions":[{"name":["x"],"question":"What is n?","options":["A number",["b"],{"text":"A name",' .
            '"feedback":{}}],"correct":" A number "},{"question":{"text":"What?"},"options":["a","b"],"correct":0},"and so on"]}';
        $result = moodle_xml_parser::parse($json);
        $this->assertSame(['What is n?'], array_column($result['questions'], 'questiontext'));
        $this->assertSame(['A number', 'A name'], array_column($result['questions'][0]['answers'], 'text'));
        $this->assertCount(2, $result['errors']);
    }

    /**
     * Comparisons such as "p<0.05" are text and stay complete, also in the question bank.
     */
    public function test_comparisons(): void {
        $this->assertSame('Is p<0.05 and x < y?', plain::strip('<p>Is p<0.05 <b>and</b> x < y?</p>'));
        $this->assertSame('p&lt;0.05 &amp; more', plain::escape('p<0.05 & more'));
        $this->assertSame('n&lt;30 <b>here</b>', plain::escape('n<30 <b>here</b>'));

        $result = distractor_parser::parse('{"distractors":[{"text":"p<0.1"},{"text":"p<0.05"}]}', 'p<0.05', []);
        $this->assertSame(['p<0.1'], array_column($result['distractors'], 'text'));

        // The example backend found no question in a text with such a sign.
        $request = \local_aibridge\local\prompts::quiz_xml('A sample with n<30 learners is small. ' .
            'The median resists outliers better than the mean.', 2, 'Samples', \context_system::instance()->id);
        $draft = (new \local_aibridge\client\mock_provider())->complete($request, '')->text;
        $this->assertCount(2, moodle_xml_parser::parse($draft)['questions']);
        $this->assertStringContainsString('n&lt;30', $draft);

        $questions = gift_parser::parse('::T::Is n<30 small? {=n<30 & more ~n<5 ~n>30}')['questions'];
        $xml = moodle_xml_parser::write($questions);
        $this->assertStringContainsString('<p>Is n&lt;30 small?</p>', $xml);
        $this->assertStringContainsString('<![CDATA[n&lt;30 &amp; more]]>', $xml);
        // A second round, as after a review by the teacher, changes nothing.
        $this->assertSame($xml, moodle_xml_parser::write(moodle_xml_parser::parse($xml)['questions']));
        // A forum post can make a model write a script. The question bank would run it.
        $evil = moodle_xml_parser::write([['type' => 'multichoice', 'name' => 'E',
            'questiontext' => 'x <img src=x onerror=alert(1)>', 'generalfeedback' => '',
            'single' => true, 'answers' => [['text' => '<script>alert(2)</script><b>a</b>',
            'fraction' => 100.0, 'feedback' => '<a href="javascript:alert(3)">b</a>']]]]);
        $this->assertStringContainsString('<b>a</b>', $evil);
        $this->assertStringNotContainsString('alert', $evil);
        // Short answers are compared as plain text.
        $short = gift_parser::parse('::S::Sign? {=p<0.05 =p < 0.05}')['questions'];
        $this->assertStringContainsString('<![CDATA[p<0.05]]>', moodle_xml_parser::write($short));
        // The check for solutions reads the whole reply.
        $this->assertFalse(modes::check(modes::SOCRATIC, 'As n<30, is it mitosis?', ['mitosis'])['ok']);
    }
}
