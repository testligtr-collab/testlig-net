<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

final readonly class StudentImportRow
{
    public function __construct(
        public int $row,
        public string $firstName,
        public string $lastName,
        public string $schoolNumber,
        public string $grade,
        public string $section,
    ) {
    }
}
