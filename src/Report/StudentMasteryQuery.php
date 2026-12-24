<?php

declare(strict_types=1);

namespace App\Report;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Görev 84 PR B: one student's outcome mastery, read from outcome_mastery_snapshots.
 * Callers must already have proven that the viewer may see this student.
 */
final class StudentMasteryQuery
{
    public const WEAK_BELOW = 60;
    public const MIN_QUESTIONS = 5;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{subjects: list<array{name: string, correct: int, total: int, percent: int, rows: list<array{code: ?string, description: string, topic: ?string, correct: int, total: int, percent: int, state: string, lastAt: string}>}>, weak: list<array{subject: string, code: ?string, description: string, topic: ?string, correct: int, total: int, percent: int}>, totals: array{correct: int, total: int, outcomes: int}}
     */
    public function forStudent(Uuid $studentId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.name AS subject_name, s.id AS subject_id, o.code AS code, o.description AS description,
                    t.title AS topic_title, m.correct_count AS correct, m.total_count AS total, m.last_attempt_at AS last_at
             FROM outcome_mastery_snapshots m
             INNER JOIN subjects s ON s.id = m.subject_id
             LEFT JOIN curriculum_learning_outcomes o ON o.id = m.learning_outcome_id
             LEFT JOIN curriculum_topics t ON t.id = o.topic_id
             WHERE m.user_id = :u
             ORDER BY s.name ASC, (o.code IS NULL) ASC, o.code ASC',
            ['u' => $studentId->toBinary()],
        );

        $subjects = [];
        $weak = [];
        $totalCorrect = 0;
        $totalAll = 0;
        foreach ($rows as $row) {
            $correct = (int) $row['correct'];
            $total = (int) $row['total'];
            $percent = $total > 0 ? (int) round(100 * $correct / $total) : 0;
            $state = $total < self::MIN_QUESTIONS ? 'few' : ($percent < self::WEAK_BELOW ? 'weak' : ($percent < 80 ? 'ok' : 'strong'));
            $key = bin2hex((string) $row['subject_id']);
            $subjects[$key] ??= ['name' => (string) $row['subject_name'], 'correct' => 0, 'total' => 0, 'percent' => 0, 'rows' => []];
            $subjects[$key]['correct'] += $correct;
            $subjects[$key]['total'] += $total;
            $code = null === $row['code'] ? null : (string) $row['code'];
            $description = null === $code ? 'Kazanımı belirsiz sorular' : (string) $row['description'];
            $topic = null === $row['topic_title'] ? null : (string) $row['topic_title'];
            $subjects[$key]['rows'][] = [
                'code' => $code,
                'description' => $description,
                'topic' => $topic,
                'correct' => $correct,
                'total' => $total,
                'percent' => $percent,
                'state' => null === $code ? 'unknown' : $state,
                'lastAt' => (string) $row['last_at'],
            ];
            if ('weak' === $state && null !== $code) {
                $weak[] = ['subject' => (string) $row['subject_name'], 'code' => $code, 'description' => $description, 'topic' => $topic, 'correct' => $correct, 'total' => $total, 'percent' => $percent];
            }
            $totalCorrect += $correct;
            $totalAll += $total;
        }
        foreach ($subjects as &$subject) {
            $subject['percent'] = $subject['total'] > 0 ? (int) round(100 * $subject['correct'] / $subject['total']) : 0;
        }
        unset($subject);
        usort($weak, static fn (array $a, array $b): int => [$a['percent'], -$a['total']] <=> [$b['percent'], -$b['total']]);

        return [
            'subjects' => array_values($subjects),
            'weak' => $weak,
            'totals' => ['correct' => $totalCorrect, 'total' => $totalAll, 'outcomes' => \count($rows)],
        ];
    }
}
