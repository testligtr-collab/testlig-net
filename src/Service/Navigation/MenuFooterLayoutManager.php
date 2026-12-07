<?php

declare(strict_types=1);

namespace App\Service\Navigation;

use App\Dto\SecurityAuditContext;
use App\Entity\MenuFooterLayout;
use App\Entity\SitePage;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SitePageStatus;
use App\Exception\MenuFooterLayoutException;
use App\Navigation\MenuFooterCatalog;
use App\Navigation\MenuFooterItemDefinition;
use App\Repository\MenuFooterLayoutRepository;
use App\Repository\SitePageRepository;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Validates and persists public menu and footer group ordering and visibility under
 * SuperAdmin-only fresh DB authorization and optimistic version locking.
 */
final class MenuFooterLayoutManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MenuFooterLayoutRepository $layouts,
        private readonly MenuFooterLayoutResolver $resolver,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        private readonly ?SitePageRepository $pages = null,
    ) {
    }

    public function save(
        Uuid $actorId,
        int $expectedVersion,
        mixed $groupsInput,
        mixed $visibilityInput,
        mixed $aboutPageIdInput = null,
    ): MenuFooterSaveResult {
        if ($expectedVersion < 0) {
            throw MenuFooterLayoutException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        $normalizedGroups = $this->validateAndNormalize($groupsInput, $visibilityInput);
        $aboutPageId = $this->normalizeAboutPageId($aboutPageIdInput);
        $configToStore = $this->mergeAboutIntoConfig($normalizedGroups, $aboutPageId);

        return $this->transactional(function () use ($actorId, $expectedVersion, $normalizedGroups, $aboutPageId, $configToStore): MenuFooterSaveResult {
            $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
            if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                throw MenuFooterLayoutException::unauthorized();
            }

            $now = UtcInstant::ensure($this->clock->now());
            $existing = $this->layouts->findDefaultForUpdate();

            if (!$existing instanceof MenuFooterLayout) {
                if (0 !== $expectedVersion) {
                    throw MenuFooterLayoutException::conflict();
                }

                $this->assertNewPagesPublished($normalizedGroups, []);
                $this->assertAboutPagePublishable($aboutPageId);

                if ($normalizedGroups === MenuFooterCatalog::defaultEntries() && '' === $aboutPageId) {
                    $resolved = $this->resolver->resolveStored($normalizedGroups, 0, false, null);

                    return new MenuFooterSaveResult(false, 0, $resolved);
                }

                $layout = MenuFooterLayout::createDefault($configToStore, $freshActor, $now);
                try {
                    $this->layouts->insertDefault($layout, $configToStore, $freshActor, $now);
                } catch (UniqueConstraintViolationException) {
                    throw MenuFooterLayoutException::conflict();
                }

                $this->recordAudit($freshActor, $layout->getId(), 1, $configToStore);
                $this->entityManager->flush();

                $resolved = $this->resolver->resolveStored($configToStore, 1, true, $now);

                return new MenuFooterSaveResult(true, 1, $resolved);
            }

            if ($existing->getVersion() !== $expectedVersion) {
                throw MenuFooterLayoutException::conflict();
            }

            $currentResolved = $this->resolver->resolveStored(
                $existing->getLayoutConfig(),
                $existing->getVersion(),
                true,
                $existing->getUpdatedAt(),
            );
            $currentNormalized = [];
            foreach ($currentResolved->groups as $groupKey => $resolvedGroup) {
                $groupEntries = [];
                foreach ($resolvedGroup->items as $item) {
                    $groupEntries[] = [
                        'key' => $item->itemKey(),
                        'visible' => $item->configuredVisible,
                    ];
                }
                $currentNormalized[$groupKey] = $groupEntries;
            }

            if ($currentNormalized === $normalizedGroups && $currentResolved->aboutPageId === $aboutPageId) {
                return new MenuFooterSaveResult(false, $existing->getVersion(), $currentResolved);
            }

            $this->assertNewPagesPublished($normalizedGroups, $existing->getLayoutConfig());
            $this->assertAboutPagePublishable($aboutPageId);

            $updated = $this->layouts->updateWithExpectedVersion(
                $existing,
                $configToStore,
                $freshActor,
                $now,
                $expectedVersion,
            );
            if (!$updated) {
                throw MenuFooterLayoutException::conflict();
            }

            $newVersion = $expectedVersion + 1;
            $this->recordAudit($freshActor, $existing->getId(), $newVersion, $configToStore);
            $this->entityManager->flush();

            $resolved = $this->resolver->resolveStored($configToStore, $newVersion, true, $now);

            return new MenuFooterSaveResult(true, $newVersion, $resolved);
        });
    }

    private function normalizeAboutPageId(mixed $value): string
    {
        if (null === $value) {
            $value = '';
        }
        if (!\is_string($value)) {
            throw MenuFooterLayoutException::invalid('Hakkımızda sayfası seçimi geçersiz.');
        }

        $value = trim($value);
        if ('' === $value) {
            return '';
        }

        try {
            return Uuid::fromString($value)->toRfc4122();
        } catch (\InvalidArgumentException) {
            throw MenuFooterLayoutException::invalid('Hakkımızda sayfası seçimi geçersiz; yalnız yayındaki bir CMS sayfası seçilebilir.');
        }
    }

    /**
     * @param array<string, list<array{key: string, visible: bool}>> $normalizedGroups
     *
     * @return array<string, mixed>
     */
    private function mergeAboutIntoConfig(array $normalizedGroups, string $aboutPageId): array
    {
        /** @var array<string, mixed> $config */
        $config = $normalizedGroups;
        if ('' !== $aboutPageId) {
            $config[MenuFooterCatalog::ABOUT_PAGE_ID_KEY] = $aboutPageId;
        }

        return $config;
    }

    private function assertAboutPagePublishable(string $aboutPageId): void
    {
        if ('' === $aboutPageId) {
            return;
        }

        if (null === $this->pages) {
            throw MenuFooterLayoutException::invalid('Sayfa bağlantıları şu anda doğrulanamıyor; sayfayı yenileyip tekrar deneyin.');
        }

        $pageId = Uuid::fromString($aboutPageId);
        $loaded = $this->pages->findByIdsForUpdate([$pageId]);
        $page = $loaded[$aboutPageId] ?? null;
        if (!$page instanceof SitePage) {
            throw MenuFooterLayoutException::invalid('Seçilen Hakkımızda sayfası bulunamadı; sayfayı yenileyip tekrar deneyin.');
        }
        if (SitePageStatus::Published !== $page->getStatus()) {
            throw MenuFooterLayoutException::invalid(\sprintf(
                '“%s” sayfası yayında olmadığı için Hakkımızda hedefi olarak kaydedilemez. Önce sayfayı yayımlayın veya seçimi temizleyin.',
                $page->getTitle(),
            ));
        }
    }

    /**
     * @return array<string, list<array{key: string, visible: bool}>>
     */
    private function validateAndNormalize(mixed $groupsInput, mixed $visibilityInput): array
    {
        if (!\is_array($groupsInput) || !\is_array($visibilityInput)) {
            throw MenuFooterLayoutException::invalid('Menü ve alt bilgi sıralama ile görünürlük verileri eksik veya geçersiz.');
        }

        $catalogGroups = MenuFooterCatalog::groups();
        foreach ($groupsInput as $submittedGroupKey => $unused) {
            if (!\is_string($submittedGroupKey) || null === MenuFooterCatalog::findGroup($submittedGroupKey)) {
                throw MenuFooterLayoutException::invalid('Bilinmeyen menü veya alt bilgi grubu gönderildi.');
            }
        }

        foreach ($visibilityInput as $itemKey => $unused) {
            if (!\is_string($itemKey) || (null === MenuFooterCatalog::findItem($itemKey) && null === MenuFooterCatalog::pageIdFromKey($itemKey))) {
                throw MenuFooterLayoutException::invalid('Görünürlük bilgisinde bilinmeyen bağlantı kimliği gönderildi.');
            }
        }

        $globalSeen = [];
        $normalized = [];

        foreach ($catalogGroups as $groupDef) {
            if (!\array_key_exists($groupDef->key, $groupsInput) || !\is_array($groupsInput[$groupDef->key])) {
                throw MenuFooterLayoutException::invalid(\sprintf('“%s” grubunun öğe sırası eksik veya geçersiz.', $groupDef->title));
            }

            $expectedItems = MenuFooterCatalog::itemsForGroup($groupDef->key);
            $submittedKeysRaw = $groupsInput[$groupDef->key];

            /** @var list<string> $submittedCatalogKeys */
            $submittedCatalogKeys = [];
            /** @var list<array{key: string, visible: bool}> $groupNormalized */
            $groupNormalized = [];
            /** @var array<string, true> $seenPageIdsInGroup */
            $seenPageIdsInGroup = [];

            foreach ($submittedKeysRaw as $rawKey) {
                if (!\is_string($rawKey) || '' === $rawKey) {
                    throw MenuFooterLayoutException::invalid('Bilinmeyen veya geçersiz bağlantı kimliği gönderildi.');
                }

                $pageId = MenuFooterCatalog::pageIdFromKey($rawKey);
                if (null !== $pageId) {
                    if (!MenuFooterCatalog::supportsPageItems($groupDef->key)) {
                        throw MenuFooterLayoutException::invalid(\sprintf(
                            '“%s” grubuna sayfa bağlantısı eklenemez.',
                            $groupDef->title,
                        ));
                    }
                    $idString = $pageId->toRfc4122();
                    if (isset($seenPageIdsInGroup[$idString])) {
                        throw MenuFooterLayoutException::invalid('Aynı sayfa aynı gruba birden çok kez eklenemez.');
                    }
                    $seenPageIdsInGroup[$idString] = true;
                    $canonicalPageKey = MenuFooterCatalog::pageKey($pageId);
                    $groupNormalized[] = [
                        'key' => $canonicalPageKey,
                        'visible' => $this->pageEntryVisibility($visibilityInput, $canonicalPageKey),
                    ];
                    continue;
                }

                $itemDef = MenuFooterCatalog::findItem($rawKey);
                if (!$itemDef instanceof MenuFooterItemDefinition) {
                    throw MenuFooterLayoutException::invalid('Bilinmeyen bağlantı kimliği gönderildi.');
                }
                if (isset($globalSeen[$rawKey])) {
                    throw MenuFooterLayoutException::invalid('Yinelenen bağlantı kimliği gönderildi.');
                }
                if ($itemDef->groupKey !== $groupDef->key) {
                    throw MenuFooterLayoutException::invalid(\sprintf(
                        '“%s” bağlantısı kendi grubu dışına taşınamaz.',
                        $itemDef->label,
                    ));
                }

                $globalSeen[$rawKey] = true;
                $submittedCatalogKeys[] = $rawKey;
                $groupNormalized[] = [
                    'key' => $rawKey,
                    'visible' => true,
                ];
            }

            if (\count($submittedCatalogKeys) !== \count($expectedItems)) {
                throw MenuFooterLayoutException::invalid(\sprintf(
                    '“%s” grubunda eksik bağlantı var; tüm kayıtlı öğeler gönderilmelidir.',
                    $groupDef->title,
                ));
            }

            /** @var array<string, bool> $visibleByCatalogKey */
            $visibleByCatalogKey = [];
            foreach ($submittedCatalogKeys as $index => $itemKey) {
                $expectedAtIndex = $expectedItems[$index];
                $itemDef = MenuFooterCatalog::findItem($itemKey);
                if (!$itemDef instanceof MenuFooterItemDefinition) {
                    throw MenuFooterLayoutException::invalid('Bilinmeyen bağlantı kimliği gönderildi.');
                }

                if (!$expectedAtIndex->canReorder && $expectedAtIndex->key !== $itemKey) {
                    throw MenuFooterLayoutException::invalid(\sprintf(
                        '“%s” bağlantısı sabit konumdadır; sırası değiştirilemez.',
                        $expectedAtIndex->label,
                    ));
                }

                if (!$itemDef->canReorder && $expectedAtIndex->key !== $itemKey) {
                    throw MenuFooterLayoutException::invalid(\sprintf(
                        '“%s” bağlantısı sabit konumdadır; sırası değiştirilemez.',
                        $itemDef->label,
                    ));
                }

                if (!\array_key_exists($itemKey, $visibilityInput)) {
                    throw MenuFooterLayoutException::invalid('Tüm bağlantılar için görünürlük değeri gönderilmelidir.');
                }

                $rawVisibility = $visibilityInput[$itemKey];
                if ('1' === $rawVisibility || true === $rawVisibility) {
                    $visible = true;
                } elseif ('0' === $rawVisibility || false === $rawVisibility) {
                    $visible = false;
                } else {
                    throw MenuFooterLayoutException::invalid('Geçersiz görünürlük değeri gönderildi.');
                }

                if (!$itemDef->canHide && !$visible) {
                    throw MenuFooterLayoutException::invalid(\sprintf(
                        '“%s” bağlantısı zorunlu olduğu için gizlenemez.',
                        $itemDef->label,
                    ));
                }

                $visibleByCatalogKey[$itemKey] = $visible;
            }

            foreach ($groupNormalized as &$entry) {
                if (isset($visibleByCatalogKey[$entry['key']])) {
                    $entry['visible'] = $visibleByCatalogKey[$entry['key']];
                }
            }
            unset($entry);

            $normalized[$groupDef->key] = $groupNormalized;
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $visibilityInput
     */
    private function pageEntryVisibility(array $visibilityInput, string $pageKey): bool
    {
        if (!\array_key_exists($pageKey, $visibilityInput)) {
            return true;
        }

        $rawVisibility = $visibilityInput[$pageKey];
        if ('1' === $rawVisibility || true === $rawVisibility) {
            return true;
        }
        if ('0' === $rawVisibility || false === $rawVisibility) {
            return false;
        }

        throw MenuFooterLayoutException::invalid('Geçersiz görünürlük değeri gönderildi.');
    }

    /**
     * Verifies that every page entry which is new for its group still exists and is published
     * at save time. Entries already stored in the same group may be kept or removed in any
     * publication state; only fresh placements require a live page.
     *
     * @param array<string, list<array{key: string, visible: bool}>> $normalized
     * @param array<array-key, mixed>                                $existingConfig
     */
    private function assertNewPagesPublished(array $normalized, array $existingConfig): void
    {
        /** @var array<string, array<string, true>> $existingByGroup */
        $existingByGroup = [];
        foreach ($existingConfig as $groupKey => $entries) {
            if (!\is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if (\is_array($entry) && \is_string($entry['key'] ?? null)) {
                    $existingByGroup[$groupKey][$entry['key']] = true;
                }
            }
        }

        /** @var array<string, Uuid> $newPageIds */
        $newPageIds = [];
        foreach ($normalized as $groupKey => $entries) {
            foreach ($entries as $entry) {
                $pageId = MenuFooterCatalog::pageIdFromKey($entry['key']);
                if (null === $pageId) {
                    continue;
                }
                if (isset($existingByGroup[$groupKey][$entry['key']])) {
                    continue;
                }
                $newPageIds[$pageId->toRfc4122()] = $pageId;
            }
        }

        if ([] === $newPageIds) {
            return;
        }

        if (null === $this->pages) {
            throw MenuFooterLayoutException::invalid('Sayfa bağlantıları şu anda doğrulanamıyor; sayfayı yenileyip tekrar deneyin.');
        }

        $loaded = $this->pages->findByIdsForUpdate(array_values($newPageIds));
        foreach ($newPageIds as $idString => $pageId) {
            $page = $loaded[$idString] ?? null;
            if (!$page instanceof SitePage) {
                throw MenuFooterLayoutException::invalid('Seçilen sayfalardan biri bulunamadı; sayfayı yenileyip tekrar deneyin.');
            }
            if (SitePageStatus::Published !== $page->getStatus()) {
                throw MenuFooterLayoutException::invalid(\sprintf(
                    '“%s” sayfası yayında olmadığı için yeni bağlantı olarak eklenemez. Önce sayfayı yayımlayın veya eklemeyi kaldırın.',
                    $page->getTitle(),
                ));
            }
        }
    }

    /**
     * @param array<string, mixed> $normalized
     */
    private function recordAudit(User $actor, Uuid $layoutId, int $version, array $normalized): void
    {
        $hiddenKeys = [];
        $visibleCount = 0;

        foreach ($normalized as $groupKey => $entries) {
            if (MenuFooterCatalog::ABOUT_PAGE_ID_KEY === $groupKey || !\is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if (!\is_array($entry)) {
                    continue;
                }
                $visible = $entry['visible'] ?? true;
                $key = $entry['key'] ?? null;
                if (true === $visible) {
                    ++$visibleCount;
                } elseif (\is_string($key)) {
                    $hiddenKeys[] = $key;
                }
            }
        }

        $headerOrder = $this->auditOrderKeys($normalized[MenuFooterCatalog::GROUP_HEADER] ?? null);
        $exploreOrder = $this->auditOrderKeys($normalized[MenuFooterCatalog::GROUP_FOOTER_EXPLORE] ?? null);
        $guidanceOrder = $this->auditOrderKeys($normalized[MenuFooterCatalog::GROUP_FOOTER_GUIDANCE] ?? null);
        $aboutPageId = $normalized[MenuFooterCatalog::ABOUT_PAGE_ID_KEY] ?? '';
        if (!\is_string($aboutPageId)) {
            $aboutPageId = '';
        }

        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::MenuFooterUpdated,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'menu_footer_layout',
                'resource_id' => $layoutId->toRfc4122(),
                'version' => $version,
                'header_order' => $headerOrder,
                'footer_explore_order' => $exploreOrder,
                'footer_guidance_order' => $guidanceOrder,
                'hidden_item_keys' => $hiddenKeys,
                'visible_item_count' => $visibleCount,
                'about_page_id' => $aboutPageId,
            ],
        ), false);
    }

    /**
     * @return list<string>
     */
    private function auditOrderKeys(mixed $entries): array
    {
        if (!\is_array($entries)) {
            return [];
        }

        $keys = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $key = $entry['key'] ?? null;
            if (\is_string($key)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function transactional(callable $callback): mixed
    {
        $attempt = 0;
        while (true) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                $result = $callback();
                $this->entityManager->flush();
                $connection->commit();

                return $result;
            } catch (MenuFooterLayoutException $e) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                if ($this->entityManager->isOpen()) {
                    $this->entityManager->clear();
                }

                throw $e;
            } catch (DeadlockException|LockWaitTimeoutException $e) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                if ($this->entityManager->isOpen()) {
                    $this->entityManager->clear();
                }
                ++$attempt;
                if ($attempt >= 3) {
                    throw $e;
                }
            } catch (\Throwable $e) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                $this->entityManager->close();

                throw $e;
            }
        }
    }
}
