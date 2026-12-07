<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminQnaOverviewPage
{
    /**
     * @param list<AdminQnaOverviewRow> $rows
     */
    public function __construct(
        public int $total,
        public int $pendingCount,
        public int $answeredCount,
        public int $page,
        public int $lastPage,
        public array $rows,
    ) {
    }
}
