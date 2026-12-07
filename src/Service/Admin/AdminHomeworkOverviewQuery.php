<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\AdminHomeworkOverviewRow;
use App\Enum\HomeworkAssignmentStatus;
use App\Repository\HomeworkAssignmentRepository;
use App\Time\UtcInstant;

/**
 * Read model for the SuperAdmin homework overview. Never loads submission bodies.
 */
final class AdminHomeworkOverviewQuery
{
    public function __construct(
        private readonly HomeworkAssignmentRepository $assignments,
    ) {
    }

    public function countAssigned(): int
    {
        return $this->assignments->countAssignedForAdminOverview();
    }

    /**
     * @return list<AdminHomeworkOverviewRow>
     */
    public function listAssigned(int $offset, int $limit): array
    {
        $rows = [];
        foreach ($this->assignments->adminOverviewRows($offset, $limit) as $row) {
            $status = $row['status'];
            if (!$status instanceof HomeworkAssignmentStatus) {
                $status = HomeworkAssignmentStatus::from((string) $status);
            }

            $dueAt = $row['dueAt'];
            if (!$dueAt instanceof \DateTimeImmutable) {
                $dueAt = new \DateTimeImmutable((string) $dueAt, new \DateTimeZone('UTC'));
            }

            $rows[] = new AdminHomeworkOverviewRow(
                (string) $row['title'],
                (string) $row['institutionName'],
                (string) $row['classroomName'],
                $status->labelTr(),
                $status->value,
                UtcInstant::ensure($dueAt),
                (int) $row['submissionCount'],
            );
        }

        return $rows;
    }
}
