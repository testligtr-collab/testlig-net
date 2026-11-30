<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminQnaPublicationRow
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $publicTitle,
        public string $statusKey,
        public string $statusVariant,
        public string $statusLabel,
        public string $sourceVisibilityKey,
        public string $sourceVisibilityVariant,
        public string $sourceVisibilityLabel,
        public string $subjectName,
        public string $contextLabel,
        public string $updatedAtLocal,
        public ?string $publishedAtLocal,
    ) {
    }
}
