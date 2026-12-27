<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Institution;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Institution panel week view (Monday–Sunday, Europe/Istanbul): tests submitted each day by the
 * institution's own active student members. Counts only; no student data leaves the query.
 */
final class InstitutionWeeklyTests
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{days: list<array{label: string, count: int}>, total: int, students: int}
     */
    public function forInstitution(Institution $institution): array
    {
        $zone = new \DateTimeZone('Europe/Istanbul');
        $utc = new \DateTimeZone('UTC');
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $monday = $now->modify('monday this week')->setTime(0, 0);
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT a.submitted_at, a.user_id FROM assessment_attempts a
             INNER JOIN institution_memberships m ON m.user_id = a.user_id AND m.institution_id = ? AND m.role = ? AND m.status = ?
             WHERE a.cancelled_at IS NULL AND a.submitted_at >= ? AND a.submitted_at < ?',
            [
                $institution->getId()->toBinary(),
                'student',
                'active',
                $monday->setTimezone($utc)->format('Y-m-d H:i:s'),
                $monday->modify('+7 days')->setTimezone($utc)->format('Y-m-d H:i:s'),
            ],
        );
        $counts = array_fill(0, 7, 0);
        $students = [];
        foreach ($rows as $row) {
            $submitted = $row['submitted_at'] ?? null;
            if (!\is_string($submitted)) {
                continue;
            }
            $local = (new \DateTimeImmutable($submitted, $utc))->setTimezone($zone);
            ++$counts[(int) $local->format('N') - 1];
            $students[bin2hex((string) $row['user_id'])] = true;
        }
        $days = [];
        foreach (['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'] as $index => $label) {
            $days[] = ['label' => $label, 'count' => $counts[$index]];
        }

        return ['days' => $days, 'total' => array_sum($counts), 'students' => \count($students)];
    }
}
