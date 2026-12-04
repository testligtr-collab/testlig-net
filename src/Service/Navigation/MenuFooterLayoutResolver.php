<?php

declare(strict_types=1);

namespace App\Service\Navigation;

use App\Entity\MenuFooterLayout;
use App\Entity\SitePage;
use App\Enum\SitePageStatus;
use App\Homepage\HomepageSectionCatalog;
use App\Navigation\MenuFooterCatalog;
use App\Navigation\MenuFooterGroupDefinition;
use App\Navigation\MenuFooterItemDefinition;
use App\Navigation\MenuFooterResolvedGroup;
use App\Navigation\MenuFooterResolvedItem;
use App\Navigation\ResolvedMenuFooterLayout;
use App\Repository\MenuFooterLayoutRepository;
use App\Repository\SitePageRepository;
use App\Service\Homepage\HomepageSectionLayoutResolver;
use Symfony\Component\Uid\Uuid;

/**
 * Resolves the active visitor menu and footer layout from persisted config or code defaults.
 *
 * Unknown, duplicate, misplaced, or malformed stored entries never raise 500s on public pages;
 * newly registered catalog items are completed at code defaults, locked links stay enforced, and
 * footer anchor links targeting any homepage section hidden by #250 are suppressed automatically.
 */
final class MenuFooterLayoutResolver
{
    public function __construct(
        private readonly MenuFooterLayoutRepository $layouts,
        private readonly ?HomepageSectionLayoutResolver $homepageSections = null,
        private readonly ?SitePageRepository $pages = null,
    ) {
    }

    public function resolve(): ResolvedMenuFooterLayout
    {
        $visibleHomeKeys = $this->resolveVisibleHomepageSectionKeys();
        $row = $this->layouts->findDefault();

        if (!$row instanceof MenuFooterLayout) {
            return $this->resolveStored(
                MenuFooterCatalog::defaultEntries(),
                0,
                false,
                null,
                $visibleHomeKeys,
            );
        }

        return $this->resolveStored(
            $row->getLayoutConfig(),
            $row->getVersion(),
            true,
            $row->getUpdatedAt(),
            $visibleHomeKeys,
        );
    }

    /**
     * @param array<array-key, mixed>              $storedConfig
     * @param list<string>|null                    $visibleHomepageSectionKeys
     * @param list<MenuFooterGroupDefinition>|null $catalogGroups
     * @param list<MenuFooterItemDefinition>|null  $catalogItems
     */
    public function resolveStored(
        array $storedConfig,
        int $version,
        bool $hasSavedRecord,
        ?\DateTimeImmutable $updatedAt,
        ?array $visibleHomepageSectionKeys = null,
        ?array $catalogGroups = null,
        ?array $catalogItems = null,
    ): ResolvedMenuFooterLayout {
        $groupsCatalog = $catalogGroups ?? MenuFooterCatalog::groups();
        $itemsCatalog = $catalogItems ?? MenuFooterCatalog::items();
        $visibleHomeSet = array_flip($visibleHomepageSectionKeys ?? HomepageSectionCatalog::keys());

        /** @var array<string, MenuFooterGroupDefinition> $groupsByKey */
        $groupsByKey = [];
        foreach ($groupsCatalog as $g) {
            $groupsByKey[$g->key] = $g;
        }

        /** @var array<string, list<MenuFooterItemDefinition>> $itemsByGroup */
        $itemsByGroup = [];
        foreach ($itemsCatalog as $itemDef) {
            $itemsByGroup[$itemDef->groupKey][] = $itemDef;
        }

        /** @var array<string, list<array{key: string, visible: bool}>> $catalogDefaults */
        $catalogDefaults = [];
        foreach ($groupsCatalog as $groupDef) {
            $defEntries = [];
            foreach ($itemsByGroup[$groupDef->key] ?? [] as $itemDef) {
                $defEntries[] = [
                    'key' => $itemDef->key,
                    'visible' => $itemDef->defaultVisible,
                ];
            }
            $catalogDefaults[$groupDef->key] = $defEntries;
        }

        /** @var list<string> $ignoredStoredKeys */
        $ignoredStoredKeys = [];
        /** @var list<string> $completedMissingKeys */
        $completedMissingKeys = [];
        /** @var list<string> $suppressedAnchorKeys */
        $suppressedAnchorKeys = [];
        /** @var array<string, MenuFooterResolvedGroup> $resolvedGroups */
        $resolvedGroups = [];
        /** @var array<string, list<array{key: string, visible: bool}>> $canonicalComparable */
        $canonicalComparable = [];

        foreach ($storedConfig as $groupKey => $groupEntries) {
            if (MenuFooterCatalog::ABOUT_PAGE_ID_KEY === $groupKey) {
                continue;
            }
            if (!\is_string($groupKey) || !isset($groupsByKey[$groupKey])) {
                $ignoredStoredKeys[] = (string) $groupKey;
                continue;
            }
            if (!\is_array($groupEntries)) {
                $ignoredStoredKeys[] = $groupKey;
            }
        }

        $aboutPageId = $this->sanitizeAboutPageId($storedConfig[MenuFooterCatalog::ABOUT_PAGE_ID_KEY] ?? null);
        $pagesById = $this->loadStoredPages($storedConfig, $aboutPageId);

        foreach ($groupsCatalog as $groupDef) {
            $groupItems = $itemsByGroup[$groupDef->key] ?? [];
            /** @var array<string, MenuFooterItemDefinition> $groupItemsByKey */
            $groupItemsByKey = [];
            foreach ($groupItems as $itemDef) {
                $groupItemsByKey[$itemDef->key] = $itemDef;
            }

            $rawEntries = $storedConfig[$groupDef->key] ?? null;
            if (!\is_array($rawEntries)) {
                $rawEntries = [];
            }

            /** @var array<string, bool> $storedVisibilityByKey */
            $storedVisibilityByKey = [];
            /** @var list<array{def: MenuFooterItemDefinition, visible: bool}> $reorderableOrdered */
            $reorderableOrdered = [];
            /** @var array<string, true> $seenReorderable */
            $seenReorderable = [];

            foreach ($rawEntries as $entry) {
                if (!\is_array($entry)) {
                    continue;
                }
                $key = $entry['key'] ?? null;
                if (!\is_string($key) || '' === $key) {
                    continue;
                }

                if (null !== MenuFooterCatalog::pageIdFromKey($key)) {
                    // Page entries are resolved and positioned separately below.
                    continue;
                }

                $def = $groupItemsByKey[$key] ?? null;
                if (!$def instanceof MenuFooterItemDefinition) {
                    $ignoredStoredKeys[] = $key;
                    continue;
                }

                $rawVisible = $entry['visible'] ?? $def->defaultVisible;
                $visible = \is_bool($rawVisible) ? $rawVisible : $def->defaultVisible;
                if (!$def->canHide) {
                    $visible = true;
                }

                if (!isset($storedVisibilityByKey[$key])) {
                    $storedVisibilityByKey[$key] = $visible;
                } else {
                    $ignoredStoredKeys[] = $key;
                    continue;
                }

                if (!$def->canReorder || isset($seenReorderable[$key])) {
                    continue;
                }

                $seenReorderable[$key] = true;
                $reorderableOrdered[] = [
                    'def' => $def,
                    'visible' => $visible,
                ];
            }

            foreach ($groupItems as $def) {
                if (!$def->canReorder) {
                    if (!isset($storedVisibilityByKey[$def->key])) {
                        $completedMissingKeys[] = $def->key;
                    }
                    continue;
                }
                if (isset($seenReorderable[$def->key])) {
                    continue;
                }
                $seenReorderable[$def->key] = true;
                $completedMissingKeys[] = $def->key;
                $reorderableOrdered[] = [
                    'def' => $def,
                    'visible' => $def->defaultVisible,
                ];
            }

            $reorderableIndex = 0;
            /** @var list<array{def: MenuFooterItemDefinition, visible: bool}> $combined */
            $combined = [];
            foreach ($groupItems as $def) {
                if (!$def->canReorder) {
                    $combined[] = [
                        'def' => $def,
                        'visible' => $def->canHide ? ($storedVisibilityByKey[$def->key] ?? $def->defaultVisible) : true,
                    ];
                } else {
                    $combined[] = $reorderableOrdered[$reorderableIndex];
                    ++$reorderableIndex;
                }
            }

            /** @var list<array{catalogBefore: int, pageId: \Symfony\Component\Uid\Uuid, visible: bool}> $pageInsertions */
            $pageInsertions = [];
            if (MenuFooterCatalog::supportsPageItems($groupDef->key)) {
                $catalogSeenCount = 0;
                /** @var array<string, true> $seenPageIds */
                $seenPageIds = [];
                foreach ($rawEntries as $entry) {
                    if (!\is_array($entry)) {
                        continue;
                    }
                    $key = $entry['key'] ?? null;
                    if (!\is_string($key) || '' === $key) {
                        continue;
                    }
                    $pageId = MenuFooterCatalog::pageIdFromKey($key);
                    if (null === $pageId) {
                        if (isset($groupItemsByKey[$key])) {
                            ++$catalogSeenCount;
                        }
                        continue;
                    }
                    $idString = $pageId->toRfc4122();
                    if (isset($seenPageIds[$idString])) {
                        $ignoredStoredKeys[] = $key;
                        continue;
                    }
                    $seenPageIds[$idString] = true;
                    $rawPageVisible = $entry['visible'] ?? true;
                    $pageInsertions[] = [
                        'catalogBefore' => $catalogSeenCount,
                        'pageId' => $pageId,
                        'visible' => \is_bool($rawPageVisible) ? $rawPageVisible : true,
                    ];
                }
            } else {
                foreach ($rawEntries as $entry) {
                    if (!\is_array($entry)) {
                        continue;
                    }
                    $key = $entry['key'] ?? null;
                    if (\is_string($key) && null !== MenuFooterCatalog::pageIdFromKey($key)) {
                        $ignoredStoredKeys[] = $key;
                    }
                }
            }

            $resolvedItems = [];
            $comparableGroup = [];
            $position = 0;
            $catalogPlaced = 0;
            $nextInsertion = 0;
            $insertionCount = \count($pageInsertions);
            $placePageItem = static function (array $insertion) use (&$resolvedItems, &$comparableGroup, &$position, $pagesById): void {
                ++$position;
                $page = $pagesById[$insertion['pageId']->toRfc4122()] ?? null;
                $published = $page instanceof SitePage && SitePageStatus::Published === $page->getStatus();
                $resolvedItems[] = new MenuFooterResolvedItem(
                    definition: null,
                    position: $position,
                    configuredVisible: $insertion['visible'],
                    effectiveVisible: $insertion['visible'] && $published,
                    suppressedByHiddenHomeSection: false,
                    pageId: $insertion['pageId'],
                    pageTitle: $page?->getTitle(),
                    pageSlug: $page?->getSlug(),
                    pagePublished: $published,
                    pageMissing: !$page instanceof SitePage,
                );
                $comparableGroup[] = [
                    'key' => MenuFooterCatalog::pageKey($insertion['pageId']),
                    'visible' => $insertion['visible'],
                ];
            };

            foreach ($combined as $entry) {
                while ($nextInsertion < $insertionCount && $pageInsertions[$nextInsertion]['catalogBefore'] <= $catalogPlaced) {
                    $placePageItem($pageInsertions[$nextInsertion]);
                    ++$nextInsertion;
                }

                $def = $entry['def'];
                $configuredVisible = $entry['visible'];
                $suppressed = null !== $def->targetHomepageSectionKey && !isset($visibleHomeSet[$def->targetHomepageSectionKey]);
                $effectiveVisible = $configuredVisible && !$suppressed;
                if ($suppressed) {
                    $suppressedAnchorKeys[] = $def->key;
                }

                ++$position;
                $resolvedItems[] = new MenuFooterResolvedItem(
                    definition: $def,
                    position: $position,
                    configuredVisible: $configuredVisible,
                    effectiveVisible: $effectiveVisible,
                    suppressedByHiddenHomeSection: $suppressed,
                );
                $comparableGroup[] = [
                    'key' => $def->key,
                    'visible' => $configuredVisible,
                ];
                ++$catalogPlaced;
            }

            while ($nextInsertion < $insertionCount) {
                $placePageItem($pageInsertions[$nextInsertion]);
                ++$nextInsertion;
            }

            $resolvedGroups[$groupDef->key] = new MenuFooterResolvedGroup($groupDef, $resolvedItems);
            $canonicalComparable[$groupDef->key] = $comparableGroup;
        }

        $aboutPageUrl = null;
        $aboutPublished = false;
        $aboutMissing = false;
        if ('' !== $aboutPageId) {
            $aboutPage = $pagesById[$aboutPageId] ?? null;
            if (!$aboutPage instanceof SitePage) {
                $aboutMissing = true;
            } elseif (SitePageStatus::Published === $aboutPage->getStatus()) {
                $aboutPublished = true;
                $aboutPageUrl = '/sayfalar/'.$aboutPage->getSlug();
            }
        }

        return new ResolvedMenuFooterLayout(
            groups: $resolvedGroups,
            version: $version,
            hasSavedRecord: $hasSavedRecord,
            matchesDefaults: $canonicalComparable === $catalogDefaults && '' === $aboutPageId,
            updatedAt: $updatedAt,
            ignoredStoredKeys: array_values(array_unique($ignoredStoredKeys)),
            completedMissingKeys: array_values(array_unique($completedMissingKeys)),
            suppressedAnchorKeys: array_values(array_unique($suppressedAnchorKeys)),
            aboutPageId: $aboutPageId,
            aboutPageUrl: $aboutPageUrl,
            aboutPagePublished: $aboutPublished,
            aboutPageMissing: $aboutMissing,
        );
    }

    private function sanitizeAboutPageId(mixed $value): string
    {
        if (!\is_string($value)) {
            return '';
        }

        $value = trim($value);
        if ('' === $value) {
            return '';
        }

        try {
            return Uuid::fromString($value)->toRfc4122();
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    /**
     * Loads every page referenced by the stored layout in one query so visitor shells never
     * fan out into per-item lookups. Unknown or deleted ids simply stay absent from the map
     * and resolve as missing entries.
     *
     * @param array<array-key, mixed> $storedConfig
     *
     * @return array<string, SitePage>
     */
    private function loadStoredPages(array $storedConfig, string $aboutPageId = ''): array
    {
        if (null === $this->pages) {
            return [];
        }

        $ids = [];
        foreach ($storedConfig as $groupKey => $groupEntries) {
            if (MenuFooterCatalog::ABOUT_PAGE_ID_KEY === $groupKey) {
                continue;
            }
            if (!\is_array($groupEntries)) {
                continue;
            }
            foreach ($groupEntries as $entry) {
                if (!\is_array($entry)) {
                    continue;
                }
                $key = $entry['key'] ?? null;
                if (!\is_string($key)) {
                    continue;
                }
                $pageId = MenuFooterCatalog::pageIdFromKey($key);
                if (null !== $pageId) {
                    $ids[$pageId->toRfc4122()] = $pageId;
                }
            }
        }

        if ('' !== $aboutPageId) {
            try {
                $aboutId = Uuid::fromString($aboutPageId);
                $ids[$aboutId->toRfc4122()] = $aboutId;
            } catch (\InvalidArgumentException) {
            }
        }

        if ([] === $ids) {
            return [];
        }

        return $this->pages->findByIds(array_values($ids));
    }

    /**
     * @return list<string>
     */
    private function resolveVisibleHomepageSectionKeys(): array
    {
        if (null === $this->homepageSections) {
            return HomepageSectionCatalog::keys();
        }

        $visible = [];
        foreach ($this->homepageSections->resolve()->visibleSections as $section) {
            $visible[] = $section->key;
        }

        return $visible;
    }
}
