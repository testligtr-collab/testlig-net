<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class PublicQnaShowcasePage
{
    /**
     * @param list<PublicQnaShowcaseCard>         $rows
     * @param list<PublicQnaSubjectFilterOption>  $subjectOptions
     */
    public function __construct(
        public int $total,
        public int $page,
        public int $lastPage,
        public int $perPage,
        public array $rows,
        public array $subjectOptions,
    ) {
    }
}
