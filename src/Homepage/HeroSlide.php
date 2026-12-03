<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * One fully resolved hero slide ready for the visitor template.
 *
 * Text is plain text (escaped by Twig), the image always comes from
 * {@see HeroImageCatalog}, and the button URL is generated on the server
 * from {@see HeroButtonTargetCatalog}. A null button means the slide renders
 * without a call-to-action (no target chosen, or the target section is hidden).
 */
final readonly class HeroSlide
{
    public function __construct(
        public string $title,
        public string $lead,
        public string $imageKey,
        public string $imagePath,
        public string $imageAlt,
        public int $imageWidth,
        public int $imageHeight,
        public ?string $buttonTargetKey,
        public ?string $buttonLabel,
        public ?string $buttonHref,
        public ?string $buttonLabelCustom = null,
    ) {
    }
}
