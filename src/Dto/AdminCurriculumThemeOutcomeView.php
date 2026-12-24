<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminCurriculumThemeOutcomeView
{
    /**
     * @param list<string> $components
     */
    public function __construct(
        public string $officialCode,
        public string $description,
        public string $status,
        public ?string $alsoThemeLabel,
        public array $components,
    ) {
    }
}
