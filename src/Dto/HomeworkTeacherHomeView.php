<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Teacher block of the workspace home. Every number comes from the actor's open classrooms.
 */
final readonly class HomeworkTeacherHomeView
{
    /**
     * @param list<HomeworkTeacherClassroomSummary>  $classrooms
     * @param list<HomeworkTeacherPendingEvaluation> $pending
     */
    public function __construct(
        public array $classrooms,
        public bool $withInstitution,
        public int $studentCount,
        public int $activeHomeworkCount,
        public int $pendingCount,
        public array $pending,
    ) {
    }
}
