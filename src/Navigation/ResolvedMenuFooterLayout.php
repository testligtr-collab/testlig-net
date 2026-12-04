<?php

declare(strict_types=1);

namespace App\Navigation;

/**
 * Immutable resolved header + footer layout snapshot for admin UI, preview, and visitor shells.
 */
final class ResolvedMenuFooterLayout
{
    /**
     * @param array<string, MenuFooterResolvedGroup> $groups
     * @param list<string>                           $ignoredStoredKeys
     * @param list<string>                           $completedMissingKeys
     * @param list<string>                           $suppressedAnchorKeys
     */
    public function __construct(
        public readonly array $groups,
        public readonly int $version,
        public readonly bool $hasSavedRecord,
        public readonly bool $matchesDefaults,
        public readonly ?\DateTimeImmutable $updatedAt,
        public readonly array $ignoredStoredKeys,
        public readonly array $completedMissingKeys,
        public readonly array $suppressedAnchorKeys,
        public readonly string $aboutPageId = '',
        public readonly ?string $aboutPageUrl = null,
        public readonly bool $aboutPagePublished = false,
        public readonly bool $aboutPageMissing = false,
    ) {
    }

    public function hasAboutLink(): bool
    {
        return null !== $this->aboutPageUrl && '' !== $this->aboutPageUrl;
    }

    public function group(string $groupKey): MenuFooterResolvedGroup
    {
        if (!isset($this->groups[$groupKey])) {
            throw new \OutOfBoundsException(\sprintf('Unknown menu/footer group "%s".', $groupKey));
        }

        return $this->groups[$groupKey];
    }

    /**
     * @return list<MenuFooterResolvedGroup>
     */
    public function groupList(): array
    {
        return array_values($this->groups);
    }

    public function totalItemCount(): int
    {
        $count = 0;
        foreach ($this->groups as $group) {
            $count += \count($group->items);
        }

        return $count;
    }

    public function visibleItemCount(): int
    {
        $count = 0;
        foreach ($this->groups as $group) {
            foreach ($group->items as $item) {
                if ($item->effectiveVisible) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /**
     * Produces visitor main navigation items for both desktop header and mobile drawer.
     *
     * @return list<array{id: string, label: string, route: string|null, url: string|null, current: bool}>
     */
    public function headerNavItems(?string $currentRoute, ?string $currentPageSlug = null): array
    {
        $nav = [];
        foreach ($this->group(MenuFooterCatalog::GROUP_HEADER)->items as $resolved) {
            if (!$resolved->effectiveVisible) {
                continue;
            }
            if ($resolved->isPageItem()) {
                $nav[] = [
                    'id' => 'page',
                    'label' => (string) $resolved->pageTitle,
                    'route' => null,
                    'url' => $resolved->pagePath(),
                    'current' => 'app_public_page_show' === $currentRoute
                        && null !== $currentPageSlug
                        && $currentPageSlug === $resolved->pageSlug,
                ];
                continue;
            }
            $def = $resolved->definition;
            if (!$def instanceof MenuFooterItemDefinition) {
                continue;
            }
            $prefix = $def->activePrefix;
            $current = null !== $currentRoute && (
                null === $prefix
                    ? $currentRoute === $def->route
                    : str_starts_with($currentRoute, $prefix)
            );
            $nav[] = [
                'id' => $def->publicNavId ?? $def->key,
                'label' => $def->label,
                'route' => $def->route,
                'url' => null,
                'current' => $current,
            ];
        }

        return $nav;
    }

    /**
     * Resolves footer columns and link items for the requested visitor shell while preserving
     * per-shell defaults whenever a group stays at its default order.
     *
     * @return array<string, list<array{key: string, label: string, route: string|null, fragment: string|null, url: string|null}>>
     */
    public function footerColumnsForShell(string $shell): array
    {
        $exploreItems = $this->group(MenuFooterCatalog::GROUP_FOOTER_EXPLORE)->items;
        $guidanceGroup = $this->group(MenuFooterCatalog::GROUP_FOOTER_GUIDANCE);
        $accountItems = $this->group(MenuFooterCatalog::GROUP_FOOTER_ACCOUNT)->items;

        if (MenuFooterCatalog::SHELL_HOMEPAGE === $shell) {
            $testligItems = $this->nonNullItems([
                $this->findItemInList($exploreItems, 'footer_home'),
                $this->findItemInList($accountItems, 'footer_register'),
                $this->findItemInList($accountItems, 'footer_login'),
            ]);
            $exploreColumn = [];
            foreach ($exploreItems as $item) {
                if ('footer_home' !== $item->itemKey() && $item->effectiveVisible && $item->appliesToShell($shell) && !$this->isAboutPageDuplicate($item)) {
                    $exploreColumn[] = $item;
                }
            }
            $guidanceColumn = [];
            foreach ($guidanceGroup->items as $item) {
                if ($item->effectiveVisible && $item->appliesToShell($shell) && !$this->isAboutPageDuplicate($item)) {
                    $guidanceColumn[] = $item;
                }
            }

            return [
                'testlig' => $this->toShellLinks($shell, $testligItems),
                'explore' => $this->toShellLinks($shell, $exploreColumn),
                'guidance' => $this->toShellLinks($shell, $guidanceColumn),
            ];
        }

        if (MenuFooterCatalog::SHELL_CATALOG === $shell) {
            $exploreFiltered = [];
            foreach ($exploreItems as $item) {
                if ($item->effectiveVisible && $item->appliesToShell($shell)) {
                    $exploreFiltered[] = $item;
                }
            }
            $combined = array_merge($exploreFiltered, $this->nonNullItems([
                $this->findItemInList($accountItems, 'footer_login'),
                $this->findItemInList($accountItems, 'footer_register'),
            ]));

            return [
                'explore' => $this->toShellLinks($shell, $combined),
            ];
        }

        // General public shell (/haberler, /giris, /kayit, /gizlilik, ...)
        $guidanceItems = [];
        foreach ($guidanceGroup->items as $item) {
            if ($item->effectiveVisible && $item->appliesToShell(MenuFooterCatalog::SHELL_PUBLIC)) {
                $guidanceItems[] = $item;
            }
        }
        if (
            $guidanceGroup->keys() === MenuFooterCatalog::defaultKeysForGroup(MenuFooterCatalog::GROUP_FOOTER_GUIDANCE)
            && 2 === \count($guidanceItems)
        ) {
            // Preserve the default public_footer order ("Okullar için", then "Öğretmenler ve veliler")
            // unless the SuperAdmin explicitly reordered the Rehberlik / Kurumlar group.
            $guidanceItems = [$guidanceItems[1], $guidanceItems[0]];
        }

        $platformItems = [];
        foreach ($exploreItems as $item) {
            if ($item->effectiveVisible && $item->appliesToShell(MenuFooterCatalog::SHELL_PUBLIC)) {
                $platformItems[] = $item;
            }
        }
        $supportItems = $this->nonNullItems([
            $this->findItemInList($accountItems, 'footer_login'),
            $this->findItemInList($accountItems, 'footer_register'),
        ]);

        return [
            'platform' => $this->toShellLinks(MenuFooterCatalog::SHELL_PUBLIC, $platformItems),
            'institutions' => $this->toShellLinks(MenuFooterCatalog::SHELL_PUBLIC, $guidanceItems),
            'support' => $this->toShellLinks(MenuFooterCatalog::SHELL_PUBLIC, $supportItems),
        ];
    }

    /**
     * When the same CMS page is assigned to Yakında “Hakkımızda” and also placed as a
     * general #253 page link in a managed footer group, the managed-group copy is hidden
     * so the visitor sees the fixed “Hakkımızda” label once. Header placements are untouched.
     */
    private function isAboutPageDuplicate(MenuFooterResolvedItem $item): bool
    {
        if ('' === $this->aboutPageId || !$item->isPageItem() || null === $item->pageId) {
            return false;
        }

        return $item->pageId->toRfc4122() === $this->aboutPageId;
    }

    /**
     * @param list<MenuFooterResolvedItem|null> $items
     *
     * @return list<MenuFooterResolvedItem>
     */
    private function nonNullItems(array $items): array
    {
        $filtered = [];
        foreach ($items as $item) {
            if ($item instanceof MenuFooterResolvedItem) {
                $filtered[] = $item;
            }
        }

        return $filtered;
    }

    /**
     * @param list<MenuFooterResolvedItem> $items
     */
    private function findItemInList(array $items, string $key): ?MenuFooterResolvedItem
    {
        foreach ($items as $item) {
            if ($item->itemKey() === $key && $item->effectiveVisible) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param list<MenuFooterResolvedItem> $items
     *
     * @return list<array{key: string, label: string, route: string|null, fragment: string|null, url: string|null}>
     */
    private function toShellLinks(string $shell, array $items): array
    {
        $links = [];
        foreach ($items as $item) {
            if ($item->isPageItem()) {
                $links[] = [
                    'key' => $item->itemKey(),
                    'label' => (string) $item->pageTitle,
                    'route' => null,
                    'fragment' => null,
                    'url' => $item->pagePath(),
                ];
                continue;
            }
            $def = $item->definition;
            if (!$def instanceof MenuFooterItemDefinition) {
                continue;
            }
            $links[] = [
                'key' => $def->key,
                'label' => $def->labelForShell($shell),
                'route' => $def->route,
                'fragment' => $def->fragment,
                'url' => null,
            ];
        }

        return $links;
    }
}
