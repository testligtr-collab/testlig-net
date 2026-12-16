<?php

declare(strict_types=1);

namespace App\Navigation;

/**
 * Immutable definition of an editable or locked navigation/footer group.
 */
final class MenuFooterGroupDefinition
{
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly string $description,
        public readonly bool $hasEditableItems,
    ) {
    }
}
