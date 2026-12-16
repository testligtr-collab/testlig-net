<?php

declare(strict_types=1);

namespace App\Seo;

/**
 * Resolved homepage SEO/social metadata after applying the saved record over
 * the code defaults.
 *
 * Social fields fall back to the resolved search fields when left empty, and
 * the sharing image falls back to the catalog default. Raw (stored) values are
 * kept alongside so the admin form can show exactly what is customised and
 * what currently falls back.
 */
final readonly class ResolvedHomepageSeo
{
    /**
     * @param array{title: string, description: string, social_title: string, social_description: string, social_image: string} $stored
     */
    public function __construct(
        public string $title,
        public string $description,
        public string $socialTitle,
        public string $socialDescription,
        public HomepageSocialImageDefinition $socialImage,
        public string $socialImageUrl,
        public string $pageUrl,
        public array $stored,
        public int $version,
        public bool $hasSavedRecord,
        public ?\DateTimeImmutable $updatedAt,
    ) {
    }

    public function isCustomActive(): bool
    {
        return $this->hasSavedRecord;
    }
}
