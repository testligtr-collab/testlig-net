<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Enum\TigiSection;

final readonly class TigiMatchCandidate
{
    /**
     * @param list<string> $keywords
     */
    public function __construct(
        public string $sourceId,
        public TigiSection $section,
        public string $question,
        public array $keywords,
        public string $answer,
    ) {
    }
}
