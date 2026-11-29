<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class QnaEligibleTopicItem
{
    public function __construct(
        public string $topicKey,
        public string $subjectSlug,
        public string $subjectName,
        public string $unitSlug,
        public string $unitName,
        public string $topicSlug,
        public string $topicName,
        public string $contextLabel,
    ) {
    }
}
