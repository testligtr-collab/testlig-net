<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminQnaSubjectOption
{
    public function __construct(
        public string $id,
        public string $label,
    ) {
    }
}
