<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Entity\HomepageSectionLayout;
use App\Homepage\HomepageSectionCatalog;
use App\Homepage\HomepageSectionDefinition;
use App\Homepage\HomepageSectionItem;
use App\Homepage\ResolvedHomepageSections;
use App\Repository\HomepageSectionLayoutRepository;

/**
 * Resolves the active public homepage section layout from persisted config or code defaults.
 *
 * Unknown persisted keys are ignored without touching template resolution; missing code-registered
 * sections are completed deterministically using their catalog defaults; fixed sections retain
 * their fixed positions and mandatory visibility.
 */
final class HomepageSectionLayoutResolver
{
    public function __construct(
        private readonly HomepageSectionLayoutRepository $layouts,
    ) {
    }

    public function resolve(): ResolvedHomepageSections
    {
        $row = $this->layouts->findDefault();
        if (!$row instanceof HomepageSectionLayout) {
            return $this->resolveStored(
                HomepageSectionCatalog::defaultEntries(),
                0,
                false,
                null,
            );
        }

        return $this->resolveStored(
            $row->getSectionsConfig(),
            $row->getVersion(),
            true,
            $row->getUpdatedAt(),
        );
    }

    /**
     * @param array<array-key, mixed>              $storedEntries
     * @param list<HomepageSectionDefinition>|null $catalogDefinitions
     */
    public function resolveStored(
        array $storedEntries,
        int $version,
        bool $hasCustomLayout,
        ?\DateTimeImmutable $updatedAt,
        ?array $catalogDefinitions = null,
    ): ResolvedHomepageSections {
        $catalog = $catalogDefinitions ?? HomepageSectionCatalog::all();

        /** @var array<string, HomepageSectionDefinition> $byKey */
        $byKey = [];
        foreach ($catalog as $definition) {
            $byKey[$definition->key] = $definition;
        }

        /** @var list<HomepageSectionDefinition> $fixedFirst */
        $fixedFirst = [];
        /** @var list<HomepageSectionDefinition> $fixedLast */
        $fixedLast = [];
        /** @var list<HomepageSectionDefinition> $reorderableDefaults */
        $reorderableDefaults = [];

        foreach ($catalog as $definition) {
            if (!$definition->canReorder) {
                if (HomepageSectionCatalog::KEY_HERO === $definition->key) {
                    $fixedFirst[] = $definition;
                } else {
                    $fixedLast[] = $definition;
                }
                continue;
            }
            $reorderableDefaults[] = $definition;
        }

        /** @var array<string, bool> $storedVisibilityByKey */
        $storedVisibilityByKey = [];
        /** @var list<array{def: HomepageSectionDefinition, visible: bool}> $middleOrdered */
        $middleOrdered = [];
        /** @var array<string, true> $seenMiddle */
        $seenMiddle = [];
        /** @var list<string> $ignoredStoredKeys */
        $ignoredStoredKeys = [];

        foreach ($storedEntries as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $key = $entry['key'] ?? null;
            if (!\is_string($key) || '' === $key) {
                continue;
            }
            $definition = $byKey[$key] ?? null;
            if (!$definition instanceof HomepageSectionDefinition) {
                $ignoredStoredKeys[] = $key;
                continue;
            }

            $rawVisible = $entry['visible'] ?? $definition->defaultVisible;
            $visible = \is_bool($rawVisible) ? $rawVisible : $definition->defaultVisible;
            if (!$definition->canHide) {
                $visible = true;
            }
            $storedVisibilityByKey[$key] = $visible;

            if (!$definition->canReorder || isset($seenMiddle[$key])) {
                continue;
            }

            $seenMiddle[$key] = true;
            $middleOrdered[] = [
                'def' => $definition,
                'visible' => $visible,
            ];
        }

        /** @var list<string> $completedMissingKeys */
        $completedMissingKeys = [];
        foreach ($reorderableDefaults as $definition) {
            if (isset($seenMiddle[$definition->key])) {
                continue;
            }
            $seenMiddle[$definition->key] = true;
            $completedMissingKeys[] = $definition->key;
            $middleOrdered[] = [
                'def' => $definition,
                'visible' => $definition->defaultVisible,
            ];
        }

        /** @var list<array{def: HomepageSectionDefinition, visible: bool}> $combined */
        $combined = [];
        foreach ($fixedFirst as $definition) {
            if (!isset($storedVisibilityByKey[$definition->key])) {
                $completedMissingKeys[] = $definition->key;
            }
            $combined[] = [
                'def' => $definition,
                'visible' => true,
            ];
        }
        foreach ($middleOrdered as $entry) {
            $combined[] = $entry;
        }
        foreach ($fixedLast as $definition) {
            if (!isset($storedVisibilityByKey[$definition->key])) {
                $completedMissingKeys[] = $definition->key;
            }
            $combined[] = [
                'def' => $definition,
                'visible' => true,
            ];
        }

        $sections = [];
        $visibleSections = [];
        foreach ($combined as $index => $entry) {
            $def = $entry['def'];
            $item = new HomepageSectionItem(
                key: $def->key,
                domId: $def->domId,
                title: $def->title,
                description: $def->description,
                position: $index + 1,
                visible: $entry['visible'],
                canReorder: $def->canReorder,
                canHide: $def->canHide,
                defaultVisible: $def->defaultVisible,
                lockNote: $def->lockNote,
            );
            $sections[] = $item;
            if ($item->visible) {
                $visibleSections[] = $item;
            }
        }

        return new ResolvedHomepageSections(
            sections: $sections,
            visibleSections: $visibleSections,
            version: $version,
            hasCustomLayout: $hasCustomLayout,
            updatedAt: $updatedAt,
            ignoredStoredKeys: array_values(array_unique($ignoredStoredKeys)),
            completedMissingKeys: array_values(array_unique($completedMissingKeys)),
        );
    }
}
