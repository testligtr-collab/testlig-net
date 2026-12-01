<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * Resolved homepage section configuration ready for both admin UI and public rendering.
 */
final class ResolvedHomepageSections
{
    /**
     * @param list<HomepageSectionItem> $sections All registered sections in resolved order
     * @param list<HomepageSectionItem> $visibleSections Subset of visible sections in resolved order
     * @param list<string> $ignoredStoredKeys Stored keys omitted because they are no longer registered in code
     * @param list<string> $completedMissingKeys Code-registered keys absent from the stored row and auto-completed
     */
    public function __construct(
        public readonly array $sections,
        public readonly array $visibleSections,
        public readonly int $version,
        public readonly bool $hasCustomLayout,
        public readonly ?\DateTimeImmutable $updatedAt,
        public readonly array $ignoredStoredKeys = [],
        public readonly array $completedMissingKeys = [],
    ) {
    }
}
