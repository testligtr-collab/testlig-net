<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class AdminQnaPublicationDetail
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $publicTitle,
        public string $publicQuestionText,
        public string $publicAnswerText,
        public string $statusKey,
        public string $statusVariant,
        public string $statusLabel,
        public bool $canPublish,
        public bool $canUnpublish,
        public int $version,
        public string $createdAtLocal,
        public string $updatedAtLocal,
        public ?string $publishedAtLocal,
        public ?string $unpublishedAtLocal,
        public AdminQnaPublicationSourceContext $source,
    ) {
    }
}
