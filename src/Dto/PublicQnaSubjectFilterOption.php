<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class PublicQnaSubjectFilterOption
{
    public function __construct(
        public string $slug,
        public string $label,
    ) {
    }
}
