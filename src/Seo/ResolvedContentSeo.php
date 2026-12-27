<?php

declare(strict_types=1);

namespace App\Seo;

final readonly class ResolvedContentSeo
{
    public function __construct(
        public string $title,
        public string $description,
        public string $ogTitle,
        public string $ogDescription,
    ) {
    }
}
