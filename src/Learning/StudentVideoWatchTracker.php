<?php

declare(strict_types=1);

namespace App\Learning;

use App\Entity\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M20-video-library: records and reads a student's "izledim" marks.
 */
final class StudentVideoWatchTracker
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function mark(User $student, string $watchKey): void
    {
        if (1 !== preg_match('/^[0-9a-f]{20}$/', $watchKey)) {
            return;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO student_video_watches (user_id, watch_key, watched_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE watched_at = watched_at',
            [$student->getId()->toBinary(), $watchKey, $now],
        );
    }

    /**
     * @param list<string> $watchKeys
     *
     * @return array<string, true>
     */
    public function watched(User $student, array $watchKeys): array
    {
        if ([] === $watchKeys) {
            return [];
        }
        $rows = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT watch_key FROM student_video_watches WHERE user_id = ? AND watch_key IN (?)',
            [$student->getId()->toBinary(), $watchKeys],
            [\Doctrine\DBAL\ParameterType::BINARY, ArrayParameterType::STRING],
        );
        $out = [];
        foreach ($rows as $key) {
            if (\is_string($key)) {
                $out[$key] = true;
            }
        }

        return $out;
    }
}
