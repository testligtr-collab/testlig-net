<?php

declare(strict_types=1);

namespace App\Seo;

final readonly class HomepageSocialImageDefinition
{
    public function __construct(
        public string $key,
        public string $label,
        public string $path,
        public string $alt,
        public int $width,
        public int $height,
    ) {
    }
}
