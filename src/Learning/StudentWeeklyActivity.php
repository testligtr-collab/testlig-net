<?php

declare(strict_types=1);

namespace App\Learning;

use App\Entity\User;
use App\Service\StudentTestHistoryQuery;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Student dashboard week view (Monday–Sunday, Europe/Istanbul): what the student did each day and
 * this week's test scores next to last week's. Counts only the student's own rows.
 */
final class StudentWeeklyActivity
{
    private const ZONE = 'Europe/Istanbul';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StudentTestHistoryQuery $history,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{
     *     days: list<array{label: string, count: int, today: bool}>,
     *     total: int,
     *     tests: int,
     *     average: ?int,
     *     average_change: ?int
     * }
     */
    public function forStudent(User $student): array
    {
        $zone = new \DateTimeZone(self::ZONE);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $monday = $now->modify('monday this week')->setTime(0, 0);
        $nextMonday = $monday->modify('+7 days');
        $lastMonday = $monday->modify('-7 days');
        $utc = new \DateTimeZone('UTC');
        $from = $monday->setTimezone($utc)->format('Y-m-d H:i:s');
        $to = $nextMonday->setTimezone($utc)->format('Y-m-d H:i:s');
        $id = $student->getId()->toBinary();
        $connection = $this->entityManager->getConnection();

        $counts = array_fill(0, 7, 0);
        $tests = 0;
        foreach ([
            'tests' => 'SELECT submitted_at FROM assessment_attempts WHERE user_id = ? AND cancelled_at IS NULL AND submitted_at >= ? AND submitted_at < ?',
            'topics' => 'SELECT completed_at FROM student_topic_progress WHERE user_id = ? AND completed_at >= ? AND completed_at < ?',
            'mistakes' => 'SELECT mastered_at FROM student_mistake_mastery WHERE user_id = ? AND mastered_at >= ? AND mastered_at < ?',
        ] as $key => $sql) {
            foreach ($connection->fetchFirstColumn($sql, [$id, $from, $to]) as $value) {
                if (!\is_string($value) || '' === $value) {
                    continue;
                }
                $local = (new \DateTimeImmutable($value, $utc))->setTimezone($zone);
                $index = (int) $local->format('N') - 1;
                ++$counts[$index];
                if ('tests' === $key) {
                    ++$tests;
                }
            }
        }

        $labels = ['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'];
        $todayIndex = (int) $now->format('N') - 1;
        $days = [];
        foreach ($labels as $index => $label) {
            $days[] = ['label' => $label, 'count' => $counts[$index], 'today' => $index === $todayIndex];
        }

        $thisWeek = self::average($this->history->scoresBetween($student, $monday->setTimezone($utc), $nextMonday->setTimezone($utc)));
        $lastWeek = self::average($this->history->scoresBetween($student, $lastMonday->setTimezone($utc), $monday->setTimezone($utc)));

        return [
            'days' => $days,
            'total' => array_sum($counts),
            'tests' => $tests,
            'average' => $thisWeek,
            'average_change' => null !== $thisWeek && null !== $lastWeek ? $thisWeek - $lastWeek : null,
        ];
    }

    /**
     * @param list<array{subject: string, percent: float, finished_at: \DateTimeImmutable}> $scores
     */
    private static function average(array $scores): ?int
    {
        if ([] === $scores) {
            return null;
        }

        return (int) round(array_sum(array_column($scores, 'percent')) / \count($scores));
    }
}
