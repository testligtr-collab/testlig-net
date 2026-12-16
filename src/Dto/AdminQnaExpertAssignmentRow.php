<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminQnaExpertAssignmentRow
{
    public function __construct(
        public string $id,
        public string $expertFullName,
        public string $expertEmail,
        public string $subjectLabel,
        public string $statusLabel,
        public string $assignedAtLocal,
        public string $assignedByName,
    ) {
    }
}
