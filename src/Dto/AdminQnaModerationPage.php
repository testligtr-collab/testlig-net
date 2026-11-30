<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminQnaModerationPage
{
    /**
     * @param list<AdminQnaModerationRow> $rows
     * @param list<AdminQnaSubjectOption> $subjectOptions
     */
    public function __construct(
        public int $totalAll,
        public int $visibleCount,
        public int $hiddenCount,
        public int $filteredTotal,
        public int $page,
        public int $lastPage,
        public array $rows,
        public array $subjectOptions,
    ) {
    }
}
