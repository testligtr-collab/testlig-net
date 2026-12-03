<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * A single code-registered local image that may be used by a managed hero slide.
 *
 * Only images listed in {@see HeroImageCatalog} can be selected; uploads and remote
 * URLs are intentionally unsupported. Meaningful images carry a fixed alternative
 * text; decorative images resolve to an empty alt attribute.
 */
final readonly class HeroImageDefinition
{
    public function __construct(
        public string $key,
        public string $label,
        public string $path,
        public string $alt,
        public int $width,
        public int $height,
        public bool $decorative = false,
    ) {
    }

    public function resolvedAlt(): string
    {
        return $this->decorative ? '' : $this->alt;
    }
}
