<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminQnaExpertAssignmentPage
{
    /**
     * @param list<AdminQnaExpertAssignmentRow> $assignments
     * @param list<AdminQnaExpertOption>        $expertOptions
     * @param list<AdminQnaSubjectOption>       $subjectOptions
     */
    public function __construct(
        public array $assignments,
        public array $expertOptions,
        public array $subjectOptions,
    ) {
    }
}
