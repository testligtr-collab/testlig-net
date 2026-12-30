<?php

declare(strict_types=1);

namespace App\Report\Bot;

use App\Report\National\NationalReportFilter;
use App\Report\National\NationalReportQuery;

/**
 * Practice bot, step C (preview only): for each student with counted results, picks the weakest
 * outcomes and up to QUESTIONS_PER_SET unseen published platform questions for them. Nothing is
 * created or sent; the Super Admin / Admin sees the plan and which outcomes lack questions.
 */
final class PracticeRecommendationPlanner
{
    public const QUESTIONS_PER_SET = 10;
    public const WEAK_BELOW_PERCENT = 70;
    public const MAX_OUTCOMES = 3;
    public const MAX_STUDENTS = 200;

    public function __construct(private readonly NationalReportQuery $query)
    {
    }

    /**
     * @return array{
     *     students: list<array{user: string, member_code: string, grade: ?int, outcomes: list<array{code: string, description: string, percent: int, items: int, planned: int, available: int}>, planned: int, status: string}>,
     *     totals: array{with_data: int, ready: int, short: int, strong: int},
     *     pool_gaps: list<array{code: string, description: string, students: int, available_min: int}>,
     *     per_set: int,
     *     weak_below: int,
     *     max_students: int
     * }
     */
    public function plan(NationalReportFilter $filter): array
    {
        /** @var array<string, array{member_code: string, grade: ?int, outcomes: list<array{id: string, code: string, description: string, items: int, percent: int}>}> $byStudent */
        $byStudent = [];
        foreach ($this->query->studentOutcomeRows($filter, self::MAX_STUDENTS) as $row) {
            $byStudent[$row['user']] ??= ['member_code' => $row['member_code'] ?? '—', 'grade' => $row['grade'], 'outcomes' => []];
            $byStudent[$row['user']]['outcomes'][] = [
                'id' => $row['outcome'],
                'code' => $row['code'],
                'description' => $row['description'],
                'items' => $row['items'],
                'percent' => (int) round(100 * $row['correct'] / max(1, $row['items'])),
            ];
        }

        $students = [];
        $totals = ['with_data' => \count($byStudent), 'ready' => 0, 'short' => 0, 'strong' => 0];
        /** @var array<string, array{code: string, description: string, students: int, available_min: int}> $gaps */
        $gaps = [];
        foreach ($byStudent as $user => $student) {
            $weak = array_values(array_filter($student['outcomes'], static fn (array $o): bool => $o['percent'] < self::WEAK_BELOW_PERCENT));
            usort($weak, static fn (array $a, array $b): int => [$a['percent'], -$a['items']] <=> [$b['percent'], -$b['items']]);
            $weak = \array_slice($weak, 0, self::MAX_OUTCOMES);
            if ([] === $weak) {
                ++$totals['strong'];
                $students[] = ['user' => $user, 'member_code' => $student['member_code'], 'grade' => $student['grade'], 'outcomes' => [], 'planned' => 0, 'status' => 'strong'];
                continue;
            }

            $pool = $this->query->unseenQuestionsByOutcome($user, array_map(static fn (array $o): string => $o['id'], $weak), self::QUESTIONS_PER_SET);
            $planned = self::distribute($weak, $pool);
            $outcomes = [];
            foreach ($weak as $o) {
                $available = \count($pool[$o['id']] ?? []);
                $outcomes[] = [
                    'code' => $o['code'],
                    'description' => $o['description'],
                    'percent' => $o['percent'],
                    'items' => $o['items'],
                    'planned' => $planned[$o['id']] ?? 0,
                    'available' => $available,
                ];
                if ($available < self::QUESTIONS_PER_SET) {
                    $gaps[$o['id']] ??= ['code' => $o['code'], 'description' => $o['description'], 'students' => 0, 'available_min' => $available];
                    ++$gaps[$o['id']]['students'];
                    $gaps[$o['id']]['available_min'] = min($gaps[$o['id']]['available_min'], $available);
                }
            }
            $total = array_sum($planned);
            $status = $total >= self::QUESTIONS_PER_SET ? 'ready' : 'short';
            ++$totals[$status];
            $students[] = ['user' => $user, 'member_code' => $student['member_code'], 'grade' => $student['grade'], 'outcomes' => $outcomes, 'planned' => $total, 'status' => $status];
        }

        $gaps = array_values($gaps);
        usort($gaps, static fn (array $a, array $b): int => [$b['students'], $a['available_min']] <=> [$a['students'], $b['available_min']]);

        return [
            'students' => $students,
            'totals' => $totals,
            'pool_gaps' => $gaps,
            'per_set' => self::QUESTIONS_PER_SET,
            'weak_below' => self::WEAK_BELOW_PERCENT,
            'max_students' => self::MAX_STUDENTS,
        ];
    }

    /**
     * Round-robin over the weak outcomes (weakest first) until the set is full or the pool runs out.
     *
     * @param list<array{id: string, code: string, description: string, items: int, percent: int}> $weak
     * @param array<string, list<string>>                                                          $pool
     *
     * @return array<string, int> outcome id => planned question count
     */
    public static function distribute(array $weak, array $pool): array
    {
        $planned = [];
        $total = 0;
        do {
            $added = false;
            foreach ($weak as $o) {
                if ($total >= self::QUESTIONS_PER_SET) {
                    break 2;
                }
                $used = $planned[$o['id']] ?? 0;
                if ($used < \count($pool[$o['id']] ?? [])) {
                    $planned[$o['id']] = $used + 1;
                    ++$total;
                    $added = true;
                }
            }
        } while ($added);

        return $planned;
    }
}
