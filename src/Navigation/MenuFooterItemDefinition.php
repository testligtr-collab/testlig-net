<?php

declare(strict_types=1);

namespace App\Navigation;

/**
 * Immutable code-registered definition for one header menu or footer navigation item.
 *
 * Labels, routes, fragments, and shell variants remain strictly code-defined; persistence stores
 * only item keys, within-group positions, and allowed visibility flags.
 */
final class MenuFooterItemDefinition
{
    /**
     * @param list<string>          $shells
     * @param array<string, string> $shellLabels
     */
    public function __construct(
        public readonly string $key,
        public readonly string $groupKey,
        public readonly string $label,
        public readonly string $route,
        public readonly ?string $fragment,
        public readonly string $targetDisplay,
        public readonly ?string $activePrefix,
        public readonly ?string $publicNavId,
        public readonly ?string $targetHomepageSectionKey,
        public readonly bool $canReorder,
        public readonly bool $canHide,
        public readonly bool $defaultVisible,
        public readonly ?string $lockNote,
        public readonly array $shells,
        public readonly array $shellLabels = [],
    ) {
    }

    public function labelForShell(string $shell): string
    {
        return $this->shellLabels[$shell] ?? $this->label;
    }

    public function appliesToShell(string $shell): bool
    {
        return \in_array($shell, $this->shells, true);
    }
}
