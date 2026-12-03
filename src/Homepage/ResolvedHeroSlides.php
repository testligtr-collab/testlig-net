<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * Resolution result for the managed hero slider.
 *
 * An empty slide list means "no usable saved record": the visitor homepage
 * must fall back to the code-defined default hero exactly as before.
 */
final readonly class ResolvedHeroSlides
{
    /**
     * @param list<HeroSlide> $slides
     */
    public function __construct(
        public array $slides,
        public int $version,
        public bool $hasSavedRecord,
        public ?\DateTimeImmutable $updatedAt,
    ) {
    }

    public function slideCount(): int
    {
        return \count($this->slides);
    }

    public function isCustomActive(): bool
    {
        return $this->hasSavedRecord && [] !== $this->slides;
    }
}
