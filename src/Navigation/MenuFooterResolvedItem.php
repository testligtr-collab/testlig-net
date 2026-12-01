<?php

declare(strict_types=1);

namespace App\Navigation;

/**
 * Resolved runtime state of one catalog-registered menu or footer item.
 */
final class MenuFooterResolvedItem
{
    public function __construct(
        public readonly MenuFooterItemDefinition $definition,
        public readonly int $position,
        public readonly bool $configuredVisible,
        public readonly bool $effectiveVisible,
        public readonly bool $suppressedByHiddenHomeSection,
    ) {
    }
}
