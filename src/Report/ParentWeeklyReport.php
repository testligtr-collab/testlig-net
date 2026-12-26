<?php

declare(strict_types=1);

namespace App\Report;

use App\Presentation\ResultPresentation;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Görev 90: read-only weekly study summary for one linked child.
 * Callers must already have proven the parent may see this student.
 * Question text and answer keys are never loaded.
 */
final class ParentWeeklyReport
{
    public const ZONE = ResultPresentation::ZONE;
    public const MAX_WEEKS_BACK = 12;

    private const DAY_LABELS = ['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'];

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{
     *     monday: string,
     *     sunday: string,
     *     label: string,
     *     isCurrent: bool,
     *     previousMonday: ?string,
     *     nextMonday: ?string,
     *     finishedTests: int,
     *     questions: int,
     *     correct: int,
     *     incorrect: int,
     *     unanswered: int,
     *     averagePercent: ?int,
     *     previousAveragePercent: ?int,
     *     deltaPercent: ?int,
     *     comparison: string,
     *     topics: list<array{name: string, subject: string}>,
     *     subjects: list<array{name: string, tests: int}>,
     *     days: list<array{label: string, date: string, count: int, level: int}>,
     *     empty: bool
     * }
     */
    public function forStudent(Uuid $studentId, ?string $weekParam): array
    {
        $zone = new \DateTimeZone(self::ZONE);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $currentMonday = $this->mondayOf($now);
        $monday = $this->resolveMonday($weekParam, $currentMonday);
        $sunday = $monday->modify('+6 days');
        $startUtc = $monday->setTimezone(new \DateTimeZone('UTC'));
        $endUtc = $monday->modify('+7 days')->setTimezone(new \DateTimeZone('UTC'));

        $attempts = $this->finishedAttempts($studentId, $startUtc, $endUtc);
        $scores = $this->releasedScores(array_column($attempts, 'id'));
        $correct = 0;
        $incorrect = 0;
        $unanswered = 0;
        $percentSum = 0.0;
        $scored = 0;
        $subjectCounts = [];
        $dayCounts = array_fill(0, 7, 0);

        foreach ($attempts as $attempt) {
            $finishedLocal = $attempt['finishedAt']->setTimezone($zone);
            $dayIndex = (int) $finishedLocal->format('N') - 1;
            ++$dayCounts[$dayIndex];
            $subject = '' !== $attempt['subject'] ? $attempt['subject'] : 'Ders belirtilmemiş';
            $subjectCounts[$subject] = ($subjectCounts[$subject] ?? 0) + 1;
            $score = $scores[$attempt['id']] ?? null;
            if (null === $score) {
                continue;
            }
            $correct += $score['correct'];
            $incorrect += $score['incorrect'];
            $unanswered += $score['unanswered'];
            $percentSum += $score['percent'];
            ++$scored;
        }

        arsort($subjectCounts);
        $subjects = [];
        foreach (\array_slice($subjectCounts, 0, 3, true) as $name => $tests) {
            $subjects[] = ['name' => (string) $name, 'tests' => (int) $tests];
        }

        $average = $scored > 0 ? (int) round($percentSum / $scored) : null;
        $previousMonday = $monday->modify('-7 days');
        $previousAverage = $this->averageForWeek($studentId, $previousMonday);
        $delta = (null !== $average && null !== $previousAverage) ? $average - $previousAverage : null;
        $topics = $this->completedTopics($studentId, $startUtc, $endUtc);
        $maxDay = max($dayCounts);
        $days = [];
        for ($i = 0; $i < 7; ++$i) {
            $date = $monday->modify('+'.$i.' days');
            $count = $dayCounts[$i];
            $days[] = [
                'label' => self::DAY_LABELS[$i],
                'date' => $date->format('d.m'),
                'count' => $count,
                'level' => $this->barLevel($count, $maxDay),
            ];
        }

        $isCurrent = $monday->format('Y-m-d') === $currentMonday->format('Y-m-d');
        $earliest = $currentMonday->modify('-'.self::MAX_WEEKS_BACK.' weeks');
        $prevLink = $monday > $earliest ? $previousMonday->format('Y-m-d') : null;
        $nextLink = $isCurrent ? null : $monday->modify('+7 days')->format('Y-m-d');

        return [
            'monday' => $monday->format('Y-m-d'),
            'sunday' => $sunday->format('Y-m-d'),
            'label' => $monday->format('d.m.Y').' – '.$sunday->format('d.m.Y'),
            'isCurrent' => $isCurrent,
            'previousMonday' => $prevLink,
            'nextMonday' => $nextLink,
            'finishedTests' => \count($attempts),
            'questions' => $correct + $incorrect + $unanswered,
            'correct' => $correct,
            'incorrect' => $incorrect,
            'unanswered' => $unanswered,
            'averagePercent' => $average,
            'previousAveragePercent' => $previousAverage,
            'deltaPercent' => $delta,
            'comparison' => $this->comparisonText($delta, $previousAverage),
            'topics' => $topics,
            'subjects' => $subjects,
            'days' => $days,
            'empty' => 0 === \count($attempts) && [] === $topics,
        ];
    }

    private function resolveMonday(?string $weekParam, \DateTimeImmutable $currentMonday): \DateTimeImmutable
    {
        if (null === $weekParam || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekParam)) {
            return $currentMonday;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $weekParam, $currentMonday->getTimezone());
        if (!$parsed instanceof \DateTimeImmutable || $parsed->format('Y-m-d') !== $weekParam || '1' !== $parsed->format('N')) {
            return $currentMonday;
        }
        $earliest = $currentMonday->modify('-'.self::MAX_WEEKS_BACK.' weeks');
        if ($parsed < $earliest || $parsed > $currentMonday) {
            return $currentMonday;
        }

        return $parsed;
    }

    private function mondayOf(\DateTimeImmutable $local): \DateTimeImmutable
    {
        $monday = $local->modify('monday this week')->setTime(0, 0, 0);

        return $monday;
    }

    /**
     * @return list<array{id: string, finishedAt: \DateTimeImmutable, subject: string}>
     */
    private function finishedAttempts(Uuid $studentId, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT a.id AS id, COALESCE(a.submitted_at, a.expired_at) AS finished_at, s.name AS subject_name
             FROM assessment_attempts a
             INNER JOIN assessment_platform_practices p ON p.delivery_id = a.delivery_id AND p.user_id = a.user_id
             INNER JOIN assessments ass ON ass.id = a.assessment_id
             LEFT JOIN subjects s ON s.id = ass.subject_id
             WHERE a.user_id = :student
               AND a.status IN (\'submitted\', \'expired\')
               AND COALESCE(a.submitted_at, a.expired_at) >= :start
               AND COALESCE(a.submitted_at, a.expired_at) < :end
             ORDER BY finished_at ASC, a.id ASC',
            [
                'student' => $studentId->toBinary(),
                'start' => $startUtc->format('Y-m-d H:i:s'),
                'end' => $endUtc->format('Y-m-d H:i:s'),
            ],
        );

        $attempts = [];
        foreach ($rows as $row) {
            $finished = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $row['finished_at'], new \DateTimeZone('UTC'));
            if (!$finished instanceof \DateTimeImmutable) {
                continue;
            }
            $attempts[] = [
                'id' => Uuid::fromBinary((string) $row['id'])->toRfc4122(),
                'finishedAt' => $finished,
                'subject' => trim((string) ($row['subject_name'] ?? '')),
            ];
        }

        return $attempts;
    }

    /**
     * @param list<string> $attemptIds
     *
     * @return array<string, array{correct: int, incorrect: int, unanswered: int, percent: float}>
     */
    private function releasedScores(array $attemptIds): array
    {
        if ([] === $attemptIds) {
            return [];
        }
        $binaries = [];
        foreach ($attemptIds as $id) {
            $binaries[] = Uuid::fromString($id)->toBinary();
        }
        // Self-study practices: the child sees the latest completed score at once, so the parent does
        // too (practices are never "released"; a released run would be the same latest run).
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.attempt_id AS attempt_id, r.correct_count AS correct_count, r.incorrect_count AS incorrect_count,
                    r.unanswered_count AS unanswered_count, r.percentage AS percentage
             FROM assessment_scoring_runs r
             WHERE r.attempt_id IN (:ids)
               AND r.status = \'completed\'
               AND r.run_number = (
                   SELECT MAX(r2.run_number) FROM assessment_scoring_runs r2
                   WHERE r2.attempt_id = r.attempt_id AND r2.status = \'completed\'
               )',
            ['ids' => $binaries],
            ['ids' => ArrayParameterType::BINARY],
        );

        $scores = [];
        foreach ($rows as $row) {
            $scores[Uuid::fromBinary((string) $row['attempt_id'])->toRfc4122()] = [
                'correct' => (int) $row['correct_count'],
                'incorrect' => (int) $row['incorrect_count'],
                'unanswered' => (int) $row['unanswered_count'],
                'percent' => (float) $row['percentage'],
            ];
        }

        return $scores;
    }

    private function averageForWeek(Uuid $studentId, \DateTimeImmutable $monday): ?int
    {
        $startUtc = $monday->setTimezone(new \DateTimeZone('UTC'));
        $endUtc = $monday->modify('+7 days')->setTimezone(new \DateTimeZone('UTC'));
        $attempts = $this->finishedAttempts($studentId, $startUtc, $endUtc);
        $scores = $this->releasedScores(array_column($attempts, 'id'));
        if ([] === $scores) {
            return null;
        }
        $sum = 0.0;
        foreach ($scores as $score) {
            $sum += $score['percent'];
        }

        return (int) round($sum / \count($scores));
    }

    /**
     * @return list<array{name: string, subject: string}>
     */
    private function completedTopics(Uuid $studentId, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT topic_name, subject_name
             FROM student_topic_progress
             WHERE user_id = :student
               AND completed_at IS NOT NULL
               AND completed_at >= :start
               AND completed_at < :end
             ORDER BY completed_at ASC, topic_name ASC',
            [
                'student' => $studentId->toBinary(),
                'start' => $startUtc->format('Y-m-d H:i:s'),
                'end' => $endUtc->format('Y-m-d H:i:s'),
            ],
        );
        $topics = [];
        foreach ($rows as $row) {
            $topics[] = [
                'name' => (string) $row['topic_name'],
                'subject' => (string) $row['subject_name'],
            ];
        }

        return $topics;
    }

    private function barLevel(int $count, int $maxDay): int
    {
        if ($count <= 0 || $maxDay <= 0) {
            return 0;
        }

        return max(1, min(10, (int) round(10 * $count / $maxDay)));
    }

    private function comparisonText(?int $delta, ?int $previousAverage): string
    {
        if (null === $previousAverage) {
            return 'Geçen hafta yayımlanmış sonuç yok.';
        }
        if (null === $delta) {
            return 'Bu hafta yayımlanmış sonuç yok; geçen hafta ortalaması %'.$previousAverage.'.';
        }
        if (0 === $delta) {
            return 'Geçen haftayla aynı: %'.$previousAverage.'.';
        }
        if ($delta > 0) {
            return 'Geçen haftaya göre '.$delta.' puan yükseldi.';
        }

        return 'Geçen haftaya göre '.abs($delta).' puan düştü.';
    }
}
