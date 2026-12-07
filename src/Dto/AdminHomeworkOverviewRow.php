<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * SuperAdmin homework overview row: assignment-to-classroom aggregates only.
 */
final readonly class AdminHomeworkOverviewRow
{
    public function __construct(
        public string $title,
        public string $institutionName,
        public string $classroomName,
        public string $statusLabel,
        public string $statusValue,
        public \DateTimeImmutable $dueAt,
        public int $submissionCount,
    ) {
    }
}
