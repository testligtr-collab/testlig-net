<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Uid\Uuid;

final readonly class QnaExpertScopeDecision
{
    /**
     * @param list<Uuid> $subjectIds
     */
    private function __construct(
        public bool $eligibleRole,
        public array $subjectIds,
        public ?string $missingScopeReason,
    ) {
    }

    public static function denied(): self
    {
        return new self(false, [], null);
    }

    public static function unscoped(string $reason): self
    {
        return new self(true, [], $reason);
    }

    /**
     * @param list<Uuid> $subjectIds
     */
    public static function allowSubjects(array $subjectIds): self
    {
        return new self(true, $subjectIds, null);
    }

    public function hasAuthorizedSubjects(): bool
    {
        return $this->eligibleRole && [] !== $this->subjectIds;
    }
}
