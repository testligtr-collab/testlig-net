<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminQnaPublicationPage
{
    /**
     * @param list<AdminQnaPublicationRow>          $rows
     * @param list<AdminQnaPublicationSourceOption> $eligibleSources
     * @param list<AdminQnaSubjectOption>           $subjectOptions
     */
    public function __construct(
        public int $totalAll,
        public int $draftCount,
        public int $publishedCount,
        public int $unpublishedCount,
        public int $filteredTotal,
        public int $page,
        public int $lastPage,
        public array $rows,
        public array $eligibleSources,
        public array $subjectOptions,
    ) {
    }
}
