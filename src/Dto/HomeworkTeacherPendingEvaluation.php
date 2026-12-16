<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * A submitted, not yet evaluated homework answer the actor may open. No body text.
 */
final readonly class HomeworkTeacherPendingEvaluation
{
    public function __construct(
        public string $submissionId,
        public string $studentDisplayName,
        public string $classroomName,
        public string $title,
        public string $submittedAtLocal,
    ) {
    }
}
