<?php

declare(strict_types=1);

namespace App\Report\National;

use App\Enum\AssessmentAttemptStatus;
use App\Enum\ItemScoreOutcome;
use App\Enum\QuestionScope;
use App\Enum\QuestionStatus;
use App\Enum\ResultReleaseStatus;
use App\Enum\ScoringRunStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Türkiye-wide achievement report built from counted results: released institution results and
 * the latest scoring run of each platform practice (the same sources as OutcomeMasteryProjector),
 * one row per scored item. Location comes from the student's school (school → district → province).
 *
 * Privacy: only totals are returned, never a student. A group with fewer than $minStudents students
 * gets no numbers; an outcome with fewer than MIN_ITEMS answered items gets no percentage.
 */
final class NationalReportQuery
{
    public const MIN_STUDENTS = 5;
    public const MIN_ITEMS = 3;

    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%app.national_report_min_students%')]
        private readonly int $minStudents = self::MIN_STUDENTS,
    ) {
    }

    public function minStudents(): int
    {
        return $this->minStudents;
    }

    /**
     * @return array{students: int, items: int, correct: int, incorrect: int, unanswered: int, attempts: int, percent: ?int, suppressed: bool}
     */
    public function summary(NationalReportFilter $filter): array
    {
        [$where, $params, $types] = $this->where($filter);
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(DISTINCT src.user_id) AS students, COUNT(*) AS items, '.$this->correctSum().' AS correct,
                    SUM(CASE WHEN s.outcome = :incorrect THEN 1 ELSE 0 END) AS incorrect,
                    SUM(CASE WHEN s.outcome = :unanswered THEN 1 ELSE 0 END) AS unanswered,
                    COUNT(DISTINCT src.attempt_id) AS attempts
             '.$this->from().' WHERE '.$where,
            $params,
            $types,
        ) ?: [];
        $students = (int) ($row['students'] ?? 0);
        $items = (int) ($row['items'] ?? 0);
        $suppressed = $students < $this->minStudents;

        return [
            'students' => $students,
            'items' => $suppressed ? 0 : $items,
            'correct' => $suppressed ? 0 : (int) ($row['correct'] ?? 0),
            'incorrect' => $suppressed ? 0 : (int) ($row['incorrect'] ?? 0),
            'unanswered' => $suppressed ? 0 : (int) ($row['unanswered'] ?? 0),
            'attempts' => $suppressed ? 0 : (int) ($row['attempts'] ?? 0),
            'percent' => $suppressed || 0 === $items ? null : (int) round(100 * (int) ($row['correct'] ?? 0) / $items),
            'suppressed' => $suppressed,
        ];
    }

    /**
     * Units with their outcomes, in curriculum order. Items without an outcome are one "unknown" unit.
     *
     * @return list<array{unit: string, students: int, items: int, percent: ?int, suppressed: bool, outcomes: list<array{id: ?string, code: ?string, description: string, students: int, items: int, percent: ?int, suppressed: bool}>}>
     */
    public function unitTree(NationalReportFilter $filter): array
    {
        [$where, $params, $types] = $this->where($filter);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(cu.id)) AS unit_id, cu.title AS unit_title, cu.position AS unit_position,
                    LOWER(HEX(o.id)) AS outcome_id, o.code AS code, o.description AS description, o.position AS outcome_position,
                    COUNT(DISTINCT src.user_id) AS students, COUNT(*) AS items, '.$this->correctSum().' AS correct
             '.$this->from().' WHERE '.$where.'
             GROUP BY cu.id, cu.title, cu.position, o.id, o.code, o.description, o.position
             ORDER BY (cu.id IS NULL) ASC, cu.position ASC, cu.title ASC, o.position ASC, o.code ASC',
            $params,
            $types,
        );
        $unitStudents = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(cu.id)), COUNT(DISTINCT src.user_id) '.$this->from().' WHERE '.$where.' GROUP BY cu.id',
            $params,
            $types,
        );

        $units = [];
        foreach ($rows as $row) {
            $unitKey = null === $row['unit_id'] ? '-' : (string) $row['unit_id'];
            if (!isset($units[$unitKey])) {
                $units[$unitKey] = [
                    'unit' => null === $row['unit_id'] ? 'Kazanımı belirsiz sorular' : (string) $row['unit_title'],
                    'students' => (int) ($unitStudents[null === $row['unit_id'] ? '' : (string) $row['unit_id']] ?? 0),
                    'items' => 0,
                    'correct' => 0,
                    'outcomes' => [],
                ];
            }
            $units[$unitKey]['items'] += (int) $row['items'];
            $units[$unitKey]['correct'] += (int) $row['correct'];
            if (null !== $row['outcome_id']) {
                $units[$unitKey]['outcomes'][] = [
                    'id' => (string) $row['outcome_id'],
                    'code' => (string) $row['code'],
                    'description' => (string) $row['description'],
                ] + $this->stats((int) $row['students'], (int) $row['items'], (int) $row['correct']);
            }
        }

        $out = [];
        foreach ($units as $unit) {
            $out[] = ['unit' => $unit['unit']] + $this->stats($unit['students'], $unit['items'], $unit['correct']) + ['outcomes' => $unit['outcomes']];
        }

        /* @var list<array{unit: string, students: int, items: int, percent: ?int, suppressed: bool, outcomes: list<array{id: ?string, code: ?string, description: string, students: int, items: int, percent: ?int, suppressed: bool}>}> $out */
        return $out;
    }

    /**
     * One row per province, district or school (by $level), plus a row for students whose school is unknown.
     *
     * @param 'province'|'district'|'school' $level
     *
     * @return list<array{id: ?string, name: string, students: int, items: int, percent: ?int, suppressed: bool}>
     */
    public function ranking(NationalReportFilter $filter, string $level): array
    {
        $alias = ['province' => 'pro', 'district' => 'dis', 'school' => 'sch'][$level];
        [$where, $params, $types] = $this->where($filter);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX('.$alias.'.id)) AS id, '.$alias.'.name AS name,
                    COUNT(DISTINCT src.user_id) AS students, COUNT(*) AS items, '.$this->correctSum().' AS correct
             '.$this->from().' WHERE '.$where.'
             GROUP BY '.$alias.'.id, '.$alias.'.name',
            $params,
            $types,
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => null === $row['id'] ? null : (string) $row['id'],
                'name' => null === $row['id'] ? 'Konum bilinmiyor' : (string) $row['name'],
            ] + $this->stats((int) $row['students'], (int) $row['items'], (int) $row['correct']);
        }
        /* @var list<array{id: ?string, name: string, students: int, items: int, percent: ?int, suppressed: bool}> $out */
        usort($out, static function (array $a, array $b): int {
            if ((null === $a['id']) !== (null === $b['id'])) {
                return null === $a['id'] ? 1 : -1;
            }
            if ($a['suppressed'] !== $b['suppressed']) {
                return $a['suppressed'] ? 1 : -1;
            }

            return [$b['percent'] ?? -1, $a['name']] <=> [$a['percent'] ?? -1, $b['name']];
        });

        return $out;
    }

    /**
     * The weakest outcomes with enough students and items, with how many published platform questions they have.
     *
     * @return list<array{id: string, code: string, description: string, students: int, items: int, percent: int, questions: int}>
     */
    public function weakOutcomes(NationalReportFilter $filter, int $limit = 5): array
    {
        /** @var list<array{id: ?string, code: ?string, description: string, students: int, items: int, percent: ?int, suppressed: bool}> $weak */
        $weak = [];
        foreach ($this->unitTree($filter) as $unit) {
            foreach ($unit['outcomes'] as $outcome) {
                if (null !== $outcome['percent'] && null !== $outcome['id']) {
                    $weak[] = $outcome;
                }
            }
        }
        usort($weak, static fn (array $a, array $b): int => [$a['percent'], $b['items']] <=> [$b['percent'], $a['items']]);
        $weak = \array_slice($weak, 0, $limit);
        $counts = $this->publishedQuestionCounts(array_map(static fn (array $o): string => (string) $o['id'], $weak));
        $out = [];
        foreach ($weak as $outcome) {
            $out[] = [
                'id' => (string) $outcome['id'],
                'code' => (string) $outcome['code'],
                'description' => $outcome['description'],
                'students' => $outcome['students'],
                'items' => $outcome['items'],
                'percent' => (int) $outcome['percent'],
                'questions' => $counts[(string) $outcome['id']] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * @param list<string> $outcomeHexIds
     *
     * @return array<string, int>
     */
    public function publishedQuestionCounts(array $outcomeHexIds): array
    {
        if ([] === $outcomeHexIds) {
            return [];
        }
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(a.learning_outcome_id)), COUNT(DISTINCT q.id)
             FROM questions q
             INNER JOIN question_revisions qr ON qr.question_id = q.id AND qr.revision_number = q.current_revision_number
             INNER JOIN question_revision_alignments a ON a.revision_id = qr.id AND a.is_primary = 1
             WHERE q.status = :published AND q.scope = :platform AND a.learning_outcome_id IN (:ids)
             GROUP BY a.learning_outcome_id',
            [
                'published' => QuestionStatus::Published->value,
                'platform' => QuestionScope::Platform->value,
                'ids' => array_map(static fn (string $hex): string => (string) hex2bin($hex), $outcomeHexIds),
            ],
            ['ids' => ArrayParameterType::BINARY],
        );
        $out = [];
        foreach ($rows as $id => $count) {
            $out[(string) $id] = (int) $count;
        }

        return $out;
    }

    /**
     * Per student and outcome totals for the practice bot preview (Super Admin / Admin only; never shown
     * to other roles). Only outcomes with at least MIN_ITEMS answered items are returned.
     *
     * @return list<array{user: string, member_code: ?string, grade: ?int, outcome: string, code: string, description: string, items: int, correct: int}>
     */
    public function studentOutcomeRows(NationalReportFilter $filter, int $maxStudents = 200): array
    {
        [$where, $params, $types] = $this->where($filter);
        $params['min_items'] = self::MIN_ITEMS;
        $params['max_students'] = max(1, $maxStudents);
        $types['max_students'] = \Doctrine\DBAL\ParameterType::INTEGER;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(x.user_id)) AS user, u.member_code, sp2.grade_level AS grade,
                    LOWER(HEX(x.outcome_id)) AS outcome, o2.code, o2.description, x.items, x.correct
             FROM (
                SELECT src.user_id, o.id AS outcome_id, COUNT(*) AS items, '.$this->correctSum().' AS correct
                '.$this->from().' WHERE '.$where.' AND o.id IS NOT NULL
                GROUP BY src.user_id, o.id
                HAVING COUNT(*) >= :min_items
             ) x
             INNER JOIN (
                SELECT DISTINCT src.user_id '.$this->from().' WHERE '.$where.'
                ORDER BY src.user_id LIMIT :max_students
             ) picked ON picked.user_id = x.user_id
             INNER JOIN users u ON u.id = x.user_id
             INNER JOIN curriculum_learning_outcomes o2 ON o2.id = x.outcome_id
             LEFT JOIN student_profiles sp2 ON sp2.user_id = x.user_id
             ORDER BY u.member_code, x.user_id',
            $params,
            $types,
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'user' => (string) $row['user'],
                'member_code' => null === $row['member_code'] ? null : (string) $row['member_code'],
                'grade' => null === $row['grade'] ? null : (int) $row['grade'],
                'outcome' => (string) $row['outcome'],
                'code' => (string) $row['code'],
                'description' => (string) $row['description'],
                'items' => (int) $row['items'],
                'correct' => (int) $row['correct'],
            ];
        }

        return $out;
    }

    /**
     * Published platform questions of the given outcomes that the student has not been scored on yet.
     *
     * @param list<string> $outcomeHexIds
     *
     * @return array<string, list<string>> outcome hex id => question hex ids (oldest first)
     */
    public function unseenQuestionsByOutcome(string $userHexId, array $outcomeHexIds, int $perOutcome = 10): array
    {
        if ([] === $outcomeHexIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(a.learning_outcome_id)) AS outcome, LOWER(HEX(q.id)) AS question
             FROM questions q
             INNER JOIN question_revisions qr ON qr.question_id = q.id AND qr.revision_number = q.current_revision_number
             INNER JOIN question_revision_alignments a ON a.revision_id = qr.id AND a.is_primary = 1
             WHERE q.status = :published AND q.scope = :platform AND a.learning_outcome_id IN (:ids)
               AND NOT EXISTS (
                   SELECT 1 FROM assessment_item_scores s
                   INNER JOIN assessment_scoring_runs sr ON sr.id = s.scoring_run_id
                   INNER JOIN assessment_attempts at ON at.id = sr.attempt_id
                   WHERE s.question_id = q.id AND at.user_id = :user
               )
             ORDER BY q.created_at, q.id',
            [
                'published' => QuestionStatus::Published->value,
                'platform' => QuestionScope::Platform->value,
                'ids' => array_map(static fn (string $hex): string => (string) hex2bin($hex), $outcomeHexIds),
                'user' => (string) hex2bin($userHexId),
            ],
            ['ids' => ArrayParameterType::BINARY, 'user' => \Doctrine\DBAL\ParameterType::BINARY],
        );
        $out = [];
        foreach ($rows as $row) {
            $outcome = (string) $row['outcome'];
            if (\count($out[$outcome] ?? []) < $perOutcome) {
                $out[$outcome][] = (string) $row['question'];
            }
        }

        return $out;
    }

    /**
     * @return array{students: int, items: int, percent: ?int, suppressed: bool}
     */
    private function stats(int $students, int $items, int $correct): array
    {
        $suppressed = $students < $this->minStudents;

        return [
            'students' => $students,
            'items' => $suppressed ? 0 : $items,
            'percent' => $suppressed || $items < self::MIN_ITEMS ? null : (int) round(100 * $correct / max(1, $items)),
            'suppressed' => $suppressed,
        ];
    }

    private function correctSum(): string
    {
        return 'SUM(CASE WHEN s.outcome = :correct OR (s.outcome = :manual AND s.awarded_points >= s.maximum_points AND s.maximum_points > 0) THEN 1 ELSE 0 END)';
    }

    private function from(): string
    {
        return 'FROM (
                    SELECT sr.id AS run_id, a.id AS attempt_id, a.user_id AS user_id, a.assessment_id AS assessment_id,
                           COALESCE(a.submitted_at, sr.completed_at, a.started_at) AS finished_at
                    FROM assessment_result_active_release_guards g
                    INNER JOIN assessment_result_releases r ON r.id = g.release_id AND r.status = :released
                    INNER JOIN assessment_scoring_runs sr ON sr.id = r.scoring_run_id AND sr.status = :completed
                    INNER JOIN assessment_attempts a ON a.id = r.attempt_id AND a.status <> :cancelled
                    UNION
                    SELECT sr.id, a.id, a.user_id, a.assessment_id, COALESCE(a.submitted_at, sr.completed_at, a.started_at)
                    FROM assessment_platform_practices p
                    INNER JOIN assessment_attempts a ON a.delivery_id = p.delivery_id AND a.user_id = p.user_id AND a.status <> :cancelled
                    INNER JOIN assessment_scoring_runs sr ON sr.attempt_id = a.id AND sr.status = :completed
                    WHERE sr.run_number = (
                        SELECT MAX(sr2.run_number) FROM assessment_scoring_runs sr2
                        WHERE sr2.attempt_id = a.id AND sr2.status = :completed
                    )
                ) src
                INNER JOIN assessment_item_scores s ON s.scoring_run_id = src.run_id AND s.outcome IN (:counted)
                INNER JOIN questions q ON q.id = s.question_id
                LEFT JOIN question_revision_alignments qra ON qra.revision_id = s.question_revision_id AND qra.is_primary = 1
                LEFT JOIN curriculum_learning_outcomes o ON o.id = qra.learning_outcome_id
                LEFT JOIN curriculum_units cu ON cu.id = o.unit_id
                LEFT JOIN student_profiles sp ON sp.user_id = src.user_id
                LEFT JOIN locations sch ON sch.id = sp.school_location_id
                LEFT JOIN locations dis ON dis.id = sch.parent_id
                LEFT JOIN locations pro ON pro.id = dis.parent_id';
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function where(NationalReportFilter $filter): array
    {
        $params = [
            'correct' => ItemScoreOutcome::Correct->value,
            'incorrect' => ItemScoreOutcome::Incorrect->value,
            'unanswered' => ItemScoreOutcome::Unanswered->value,
            'manual' => ItemScoreOutcome::ManuallyGraded->value,
            'released' => ResultReleaseStatus::Released->value,
            'completed' => ScoringRunStatus::Completed->value,
            'cancelled' => AssessmentAttemptStatus::Cancelled->value,
            'counted' => [
                ItemScoreOutcome::Correct->value,
                ItemScoreOutcome::Incorrect->value,
                ItemScoreOutcome::Unanswered->value,
                ItemScoreOutcome::ManuallyGraded->value,
            ],
        ];
        $types = ['counted' => ArrayParameterType::STRING];
        $where = ['1 = 1'];
        foreach ([
            'pro.id' => ['f_province', $filter->provinceId],
            'dis.id' => ['f_district', $filter->districtId],
            'sch.id' => ['f_school', $filter->schoolId],
            'q.subject_id' => ['f_subject', $filter->subjectId],
            'cu.id' => ['f_unit', $filter->unitId],
            'o.id' => ['f_outcome', $filter->outcomeId],
            'src.assessment_id' => ['f_assessment', $filter->assessmentId],
        ] as $column => [$name, $id]) {
            if (null !== $id) {
                $where[] = $column.' = :'.$name;
                $params[$name] = $id->toBinary();
            }
        }
        if (null !== $filter->grade) {
            $where[] = 'sp.grade_level = :f_grade';
            $params['f_grade'] = $filter->grade;
        }
        if (null !== $filter->from) {
            $where[] = 'src.finished_at >= :f_from';
            $params['f_from'] = $filter->from->format('Y-m-d H:i:s');
        }
        if (null !== $filter->to) {
            $where[] = 'src.finished_at <= :f_to';
            $params['f_to'] = $filter->to->format('Y-m-d H:i:s');
        }

        return [implode(' AND ', $where), $params, $types];
    }
}
