<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * Resolved homepage section configuration ready for both admin UI and public rendering.
 *
 * - $sections: all registered sections in resolved order
 * - $visibleSections: subset of visible sections in resolved order
 * - $ignoredStoredKeys: stored keys omitted because they are no longer registered in code
 * - $completedMissingKeys: code-registered keys absent from the stored row and auto-completed
 */
final class ResolvedHomepageSections
{
    /**
     * @param list<HomepageSectionItem> $sections
     * @param list<HomepageSectionItem> $visibleSections
     * @param list<string>              $ignoredStoredKeys
     * @param list<string>              $completedMissingKeys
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
