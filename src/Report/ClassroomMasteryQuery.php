<?php

declare(strict_types=1);

namespace App\Report;

use App\Enum\StudentEnrollmentStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Görev 84 PR C/D: classroom outcome mastery from outcome_mastery_snapshots, over the
 * students actively enrolled now. Callers prove the viewer's scope first.
 *
 * Outcome aggregates of fewer than MIN_GROUP students are suppressed ("yeterli veri yok").
 */
final class ClassroomMasteryQuery
{
    public const MIN_GROUP = 10;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{outcomes: list<array{subject: string, code: ?string, description: string, students: int, correct: int, total: int, percent: ?int, suppressed: bool}>, students: list<array{name: string, correct: int, total: int, percent: ?int, weak: int}>, studentCount: int, studentsWithData: int}
     */
    public function forClassroom(Uuid $classroomId): array
    {
        $params = ['c' => $classroomId->toBinary(), 'active' => StudentEnrollmentStatus::Active->value];
        $outcomes = $this->connection->fetchAllAssociative(
            'SELECT sub.name AS subject, o.code AS code, o.description AS description,
                    COUNT(DISTINCT m.user_id) AS students, SUM(m.correct_count) AS correct, SUM(m.total_count) AS total
             FROM classroom_student_enrollments e
             INNER JOIN institution_memberships im ON im.id = e.student_membership_id
             INNER JOIN outcome_mastery_snapshots m ON m.user_id = im.user_id
             INNER JOIN subjects sub ON sub.id = m.subject_id
             LEFT JOIN curriculum_learning_outcomes o ON o.id = m.learning_outcome_id
             WHERE e.classroom_id = :c AND e.status = :active
             GROUP BY m.outcome_key, sub.name, o.code, o.description
             ORDER BY sub.name ASC, (o.code IS NULL) ASC, o.code ASC',
            $params,
        );
        $students = $this->connection->fetchAllAssociative(
            'SELECT u.first_name AS first_name, u.last_name AS last_name,
                    COALESCE(SUM(m.correct_count), 0) AS correct, COALESCE(SUM(m.total_count), 0) AS total,
                    COALESCE(SUM(CASE WHEN m.learning_outcome_id IS NOT NULL AND m.total_count >= :min AND 100 * m.correct_count < :weak * m.total_count THEN 1 ELSE 0 END), 0) AS weak
             FROM classroom_student_enrollments e
             INNER JOIN institution_memberships im ON im.id = e.student_membership_id
             INNER JOIN users u ON u.id = im.user_id
             LEFT JOIN outcome_mastery_snapshots m ON m.user_id = im.user_id
             WHERE e.classroom_id = :c AND e.status = :active
             GROUP BY u.id, u.first_name, u.last_name
             ORDER BY u.last_name ASC, u.first_name ASC',
            $params + ['min' => StudentMasteryQuery::MIN_QUESTIONS, 'weak' => StudentMasteryQuery::WEAK_BELOW],
        );

        $outRows = [];
        foreach ($outcomes as $row) {
            $n = (int) $row['students'];
            $total = (int) $row['total'];
            $suppressed = $n < self::MIN_GROUP;
            $outRows[] = [
                'subject' => (string) $row['subject'],
                'code' => null === $row['code'] ? null : (string) $row['code'],
                'description' => null === $row['code'] ? 'Kazanımı belirsiz sorular' : (string) $row['description'],
                'students' => $n,
                'correct' => $suppressed ? 0 : (int) $row['correct'],
                'total' => $suppressed ? 0 : $total,
                'percent' => $suppressed || 0 === $total ? null : (int) round(100 * (int) $row['correct'] / $total),
                'suppressed' => $suppressed,
            ];
        }
        $studentRows = [];
        $withData = 0;
        foreach ($students as $row) {
            $total = (int) $row['total'];
            if ($total > 0) {
                ++$withData;
            }
            $studentRows[] = [
                'name' => trim((string) $row['first_name'].' '.(string) $row['last_name']),
                'correct' => (int) $row['correct'],
                'total' => $total,
                'percent' => $total > 0 ? (int) round(100 * (int) $row['correct'] / $total) : null,
                'weak' => (int) $row['weak'],
            ];
        }

        return ['outcomes' => $outRows, 'students' => $studentRows, 'studentCount' => \count($studentRows), 'studentsWithData' => $withData];
    }

    /**
     * One line per classroom for an institution overview. Averages of fewer than
     * MIN_GROUP students with data are suppressed.
     *
     * @param list<Uuid> $classroomIds
     *
     * @return array<string, array{students: int, withData: int, percent: ?int}> keyed by classroom id hex
     */
    public function summaries(array $classroomIds): array
    {
        if ([] === $classroomIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(e.classroom_id)) AS cid, COUNT(DISTINCT im.user_id) AS students,
                    COUNT(DISTINCT m.user_id) AS with_data, COALESCE(SUM(m.correct_count), 0) AS correct, COALESCE(SUM(m.total_count), 0) AS total
             FROM classroom_student_enrollments e
             INNER JOIN institution_memberships im ON im.id = e.student_membership_id
             LEFT JOIN outcome_mastery_snapshots m ON m.user_id = im.user_id
             WHERE e.classroom_id IN (:ids) AND e.status = :active
             GROUP BY e.classroom_id',
            ['ids' => array_map(static fn (Uuid $id): string => $id->toBinary(), $classroomIds), 'active' => StudentEnrollmentStatus::Active->value],
            ['ids' => ArrayParameterType::BINARY],
        );
        $out = [];
        foreach ($rows as $row) {
            $withData = (int) $row['with_data'];
            $total = (int) $row['total'];
            $out[(string) $row['cid']] = [
                'students' => (int) $row['students'],
                'withData' => $withData,
                'percent' => $withData < self::MIN_GROUP || 0 === $total ? null : (int) round(100 * (int) $row['correct'] / $total),
            ];
        }

        return $out;
    }
}
