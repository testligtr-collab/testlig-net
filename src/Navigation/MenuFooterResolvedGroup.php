<?php

declare(strict_types=1);

namespace App\Navigation;

/**
 * Resolved group containing its ordered items and reorder boundary helpers.
 */
final class MenuFooterResolvedGroup
{
    /**
     * @param list<MenuFooterResolvedItem> $items
     */
    public function __construct(
        public readonly MenuFooterGroupDefinition $definition,
        public readonly array $items,
    ) {
    }

    public function firstReorderableKey(): ?string
    {
        foreach ($this->items as $item) {
            if ($item->isPageItem() || true === $item->definition?->canReorder) {
                return $item->itemKey();
            }
        }

        return null;
    }

    public function lastReorderableKey(): ?string
    {
        $last = null;
        foreach ($this->items as $item) {
            if ($item->isPageItem() || true === $item->definition?->canReorder) {
                $last = $item->itemKey();
            }
        }

        return $last;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->items as $item) {
            $keys[] = $item->itemKey();
        }

        return $keys;
    }
}
