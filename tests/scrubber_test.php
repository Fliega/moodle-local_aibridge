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

use local_aibridge\privacy\scrubber;

/**
 * Which personal data is replaced before a text goes to a model.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\privacy\scrubber
 */
final class scrubber_test extends \advanced_testcase {
    /**
     * The names of the people in a course, in the forms a text uses.
     *
     * @param string $firstname
     * @param string $lastname
     * @param string $text
     * @param string $expected
     * @dataProvider names
     */
    public function test_names(string $firstname, string $lastname, string $text, string $expected): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $gen->create_and_enrol($course, 'student', ['firstname' => $firstname, 'lastname' => $lastname, 'username' => 'p1',
            'email' => 'person@example.com']);
        $scrubber = new scrubber(\context_course::instance($course->id), [], true);
        $clean = $scrubber->scrub($text);
        $this->assertSame($expected, $clean);
        $this->assertSame($text, $scrubber->rehydrate($clean));
    }

    /**
     * Names and texts.
     *
     * @return array
     */
    public static function names(): array {
        return [
            'full name' => ['Zoë', "O'Brien", "Zoë O'Brien wrote n<30.", '[STUDENT_1] wrote n<30.'],
            'surname first' => ['Lena', 'Müller', 'Müller, Lena: 14 points', '[STUDENT_1]: 14 points'],
            'three letters' => ['Ann', 'Whitfield', 'Ann is late, as ann often is.', '[STUDENT_1] is late, as ann often is.'],
            'ordinary word' => ['Max', 'Oberhuber', 'The max of 3 and 5, says Max', 'The max of 3 and 5, says [STUDENT_1]'],
            'part of a word' => ['Lena', 'Kern', 'Helena likes Kernel', 'Helena likes Kernel'],
            'Chinese, without a space' => ['小明', '王', '我觉得王小明的答案不对', '我觉得[STUDENT_1]的答案不对'],
            'Chinese, first name' => ['小明', '王', '小明说中位数更大', '[STUDENT_1]说中位数更大'],
            'Korean with an ending' => ['민준', '김', '김민준이 답했다', '[STUDENT_1]이 답했다'],
            'Arabic' => ['محمد', 'الخطيب', 'كتب محمد الخطيب التقرير', 'كتب [STUDENT_1] التقرير'],
            'signs of a pattern' => ['J. (Jo)', 'M*ller+', 'By J. (Jo) M*ller+ today', 'By [STUDENT_1] today'],
        ];
    }

    /**
     * Numbers, addresses and chosen profile fields are replaced, also those that consist of digits only.
     */
    public function test_other_data(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $gen->create_custom_profile_field(['datatype' => 'text', 'shortname' => 'badge', 'name' => 'Badge']);
        set_config('scrubfields', 'badge', 'local_aibridge');
        set_config('scrubpatterns', "/case-\\d+/i\n/broken(/", 'local_aibridge');
        $course = $gen->create_course();
        $gen->create_and_enrol($course, 'student', ['firstname' => 'Lena', 'lastname' => 'Müller', 'idnumber' => '20261234',
            'username' => 'lm2026', 'email' => 'lena@example.com', 'profile_field_badge' => '778899']);
        $scrubber = new scrubber(\context_course::instance($course->id));
        $text = 'Mail lena@example.com or +41 44 123 45 67, number 20261234, badge 778899, login lm2026, Case-17, 10.0.0.7';
        $clean = $scrubber->scrub($text);
        foreach (['lena@', '123 45', '20261234', '778899', 'lm2026', 'Case-17', '10.0.0.7'] as $secret) {
            $this->assertStringNotContainsString($secret, $clean);
        }
        $this->assertSame($text, $scrubber->rehydrate($clean));
        $this->assertSame(7, $scrubber->redactions());

        set_config('scrubber', 0, 'local_aibridge');
        $this->assertSame($text, (new scrubber())->scrub($text));
    }
}
