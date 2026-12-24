<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

/**
 * One student row typed by an institution leader or read from an import file.
 */
final readonly class ManagedStudentInput
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $schoolNumber,
        public int $row = 0,
    ) {
    }

    public function isBlank(): bool
    {
        return '' === trim($this->firstName.$this->lastName.$this->schoolNumber);
    }
}
