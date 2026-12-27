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

namespace local_aibridge\analytics;

/**
 * Classical test theory for a quiz: item facility, discrimination, reliability, SEM and distractor efficiency.
 *
 * Facility is the mean score fraction of an item. Discrimination D compares the upper and lower 27 % of
 * attempts by total score. Reliability is Cronbach's alpha (KR-20 for dichotomous items) and the standard
 * error of measurement is SD * sqrt(1 - alpha). A distractor works when at least 5 % of attempts chose it;
 * distractor efficiency is the share of working distractors.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class psychometrics {
    /** @var float Share of attempts a distractor needs to count as working. */
    public const DISTRACTOR_MIN = 0.05;

    /** @var float Share of attempts in each of the upper and lower groups. */
    public const GROUP_SHARE = 0.27;

    /**
     * Analysis of a quiz from each learner's first finished attempt.
     *
     * Later attempts are left out: learners who saw the feedback of their first attempt would make items look
     * easier and blur discrimination.
     *
     * @param int $quizid
     * @param int[]|null $userids Only attempts of these learners, null for all.
     * @return array See {@see self::compute()}.
     */
    public static function quiz(int $quizid, ?array $userids = null): array {
        global $DB;
        $usersql = '';
        $params = ['quiz' => $quizid];
        if ($userids !== null) {
            [$insql, $inparams] = $DB->get_in_or_equal($userids ?: [0], SQL_PARAMS_NAMED, 'u');
            $usersql = " AND quiza.userid $insql";
            $params += $inparams;
        }
        $sql = "SELECT qa.id, quiza.id AS attemptid, qa.slot, qa.questionid, qa.responsesummary, s.fraction, s.state
                  FROM {quiz_attempts} quiza
                  JOIN {question_attempts} qa ON qa.questionusageid = quiza.uniqueid
                  JOIN (SELECT questionattemptid, MAX(sequencenumber) AS maxseq
                          FROM {question_attempt_steps}
                      GROUP BY questionattemptid) last ON last.questionattemptid = qa.id
                  JOIN {question_attempt_steps} s ON s.questionattemptid = qa.id AND s.sequencenumber = last.maxseq
                 WHERE quiza.quiz = :quiz AND quiza.state = 'finished' AND quiza.preview = 0 AND quiza.attempt = 1
                       AND qa.maxmark > 0 $usersql";
        $scores = [];
        $responses = [];
        $questions = [];
        $used = [];
        $ungraded = [];
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            $slot = (int)$row->slot;
            $scores[(int)$row->attemptid][$slot] = $row->fraction === null ? 0.0 : (float)$row->fraction;
            $responses[$slot][] = trim((string)$row->responsesummary);
            $questions[$slot] = (int)$row->questionid;
            $used[$slot][(int)$row->questionid] = true;
            if ($row->state === 'needsgrading') {
                $ungraded[$slot] = true;
            }
        }
        $rs->close();
        // Questions that wait for manual grading would count as wrong for everybody, so they stay out until they are graded.
        $questions = array_diff_key($questions, $ungraded);
        $scores = array_map(static fn($row) => array_diff_key($row, $ungraded), $scores);
        return self::compute($scores, $responses, $questions, array_map('count', $used)) + ['ungraded' => count($ungraded)];
    }

    /**
     * Statistics of a score matrix.
     *
     * @param array $scores attempt => slot => fraction (0 to 1).
     * @param array $responses slot => response summaries, for distractor analysis.
     * @param int[] $questions slot => question id.
     * @param int[] $variants slot => number of different questions, more than one in random slots.
     * @return array{attempts: int, alpha: float|null, sem: float|null, mean: float|null, items: array} Items have
     *     slot, questionid, facility (0 to 1), discrimination (-1 to 1), distractorefficiency (0 to 1 or null),
     *     distractors, reasons and flag.
     */
    public static function compute(array $scores, array $responses, array $questions, array $variants = []): array {
        $attempts = count($scores);
        $result = ['attempts' => $attempts, 'alpha' => null, 'sem' => null, 'mean' => null, 'items' => []];
        if ($attempts < 2) {
            return $result;
        }
        ksort($questions);
        $slots = array_keys($questions);
        // Missing slots (random questions, older quiz versions) count as unanswered.
        foreach ($scores as &$row) {
            foreach ($slots as $slot) {
                $row[$slot] ??= 0.0;
            }
        }
        unset($row);
        $totals = array_map('array_sum', $scores);
        $result = array_merge($result, self::reliability($scores, $slots, $totals));
        $result['mean'] = round(array_sum($totals) / $attempts, 2);

        arsort($totals);
        $groupsize = max(1, (int)round($attempts * self::GROUP_SHARE));
        $upper = array_slice(array_keys($totals), 0, $groupsize);
        $lower = array_slice(array_keys($totals), -$groupsize);
        $info = self::question_info(array_values($questions));
        foreach ($slots as $slot) {
            $facility = array_sum(array_column($scores, $slot)) / $attempts;
            $up = array_sum(array_map(static fn($a) => $scores[$a][$slot], $upper)) / $groupsize;
            $down = array_sum(array_map(static fn($a) => $scores[$a][$slot], $lower)) / $groupsize;
            $question = $info[$questions[$slot]] ?? null;
            if (($variants[$slot] ?? 1) > 1) {
                // A random slot has no single list of options, and its name is not that of one question.
                $question = (object)['name' => get_string('randomslot', 'local_aibridge', $variants[$slot]), 'qtype' => 'random'];
            }
            $item = ['slot' => $slot, 'questionid' => $questions[$slot], 'name' => $question->name ?? '',
                'qtype' => $question->qtype ?? '', 'facility' => round($facility, 3), 'discrimination' => round($up - $down, 2),
                'distractorefficiency' => null, 'distractors' => [], 'reasons' => []];
            if ($question && $question->qtype === 'multichoice') {
                [$item['distractors'], $item['distractorefficiency']] = self::distractors(
                    $question,
                    $responses[$slot] ?? [],
                    $attempts
                );
            }
            if ($item['discrimination'] < 0.2) {
                $item['reasons'][] = $item['discrimination'] < 0 ? 'negative' : 'lowdiscrimination';
            }
            if ($item['facility'] > 0.9) {
                $item['reasons'][] = 'tooeasy';
            } else if ($item['facility'] < 0.2) {
                $item['reasons'][] = 'toohard';
            }
            if ($item['distractorefficiency'] !== null && $item['distractorefficiency'] < 0.67) {
                $item['reasons'][] = 'weakdistractors';
            }
            $item['flag'] = (bool)$item['reasons'];
            $result['items'][] = $item;
        }
        return $result;
    }

    /**
     * Cronbach's alpha and the standard error of measurement.
     *
     * @param array $matrix attempt => slot => fraction.
     * @param int[] $slots
     * @param float[] $totals attempt => total.
     * @return array{alpha: float|null, sem: float|null}
     */
    public static function reliability(array $matrix, array $slots, array $totals): array {
        $k = count($slots);
        if ($k < 2 || count($totals) < 2) {
            return ['alpha' => null, 'sem' => null];
        }
        $itemvariance = 0.0;
        foreach ($slots as $slot) {
            $itemvariance += self::variance(array_column($matrix, $slot));
        }
        $totalvariance = self::variance(array_values($totals));
        if ($totalvariance <= 0) {
            return ['alpha' => null, 'sem' => null];
        }
        $alpha = ($k / ($k - 1)) * (1 - $itemvariance / $totalvariance);
        $sem = sqrt($totalvariance) * sqrt(max(0.0, 1 - $alpha));
        return ['alpha' => round($alpha, 3), 'sem' => round($sem, 2)];
    }

    /**
     * Sample variance.
     *
     * @param float[] $values
     * @return float
     */
    public static function variance(array $values): float {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($values) / $n;
        $sum = 0.0;
        foreach ($values as $value) {
            $sum += ($value - $mean) ** 2;
        }
        return $sum / ($n - 1);
    }

    /**
     * Names and types of questions, with multichoice answers.
     *
     * @param int[] $questionids
     * @return array
     */
    private static function question_info(array $questionids): array {
        global $DB;
        if (!$questionids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_unique($questionids));
        $questions = $DB->get_records_select('question', "id $insql", $params, '', 'id, name, qtype');
        $answers = $DB->get_records_select('question_answers', "question $insql", $params, 'id', 'id, question, answer, fraction');
        foreach ($questions as $q) {
            $q->answers = [];
        }
        foreach ($answers as $a) {
            if (isset($questions[$a->question])) {
                $questions[$a->question]->answers[] = $a;
            }
        }
        return $questions;
    }

    /**
     * How often each wrong option was chosen.
     *
     * @param \stdClass $question With answers.
     * @param string[] $responses Response summaries.
     * @param int $attempts
     * @return array{0: array, 1: float|null} Options and the share of working distractors.
     */
    private static function distractors(\stdClass $question, array $responses, int $attempts): array {
        $normalise = static fn(string $t) => \core_text::strtolower(trim(preg_replace('/\s+/u', ' ', $t)));
        $option = static fn(\stdClass $answer) => $normalise(html_to_text((string)$answer->answer, 0, false));
        $keys = array_map($option, $question->answers);
        usort($keys, static fn($a, $b) => strlen($b) <=> strlen($a));
        $counts = [];
        foreach ($responses as $response) {
            // Several chosen options are joined as "a; b". An option can contain "; " itself, so the longest go first.
            // The answers are stored as plain text, in which "<" is no tag.
            $rest = '; ' . $normalise($response) . '; ';
            foreach (array_unique($keys) as $key) {
                if ($key !== '' && str_contains($rest, '; ' . $key . '; ')) {
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $rest = str_replace('; ' . $key . '; ', '; ', $rest);
                }
            }
        }
        $options = [];
        $wrong = 0;
        $working = 0;
        foreach ($question->answers as $answer) {
            $share = ($counts[$option($answer)] ?? 0) / $attempts;
            $correct = (float)$answer->fraction > 0;
            $works = !$correct && $share >= self::DISTRACTOR_MIN;
            if (!$correct) {
                $wrong++;
                $working += $works ? 1 : 0;
            }
            $options[] = ['answerid' => (int)$answer->id, 'text' => \core_text::substr(html_to_text(
                (string)$answer->answer,
                0,
                false
            ), 0, 120), 'correct' => $correct, 'share' => round($share * 100, 1),
                'weak' => !$correct && !$works];
        }
        return [$options, $wrong ? round($working / $wrong, 3) : null];
    }
}
