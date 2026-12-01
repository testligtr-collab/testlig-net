<?php

declare(strict_types=1);

namespace App\Service\Navigation;

use App\Dto\SecurityAuditContext;
use App\Entity\MenuFooterLayout;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\MenuFooterLayoutException;
use App\Navigation\MenuFooterCatalog;
use App\Navigation\MenuFooterItemDefinition;
use App\Repository\MenuFooterLayoutRepository;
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
    ) {
    }

    public function save(
        Uuid $actorId,
        int $expectedVersion,
        mixed $groupsInput,
        mixed $visibilityInput,
    ): MenuFooterSaveResult {
        if ($expectedVersion < 0) {
            throw MenuFooterLayoutException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        $normalized = $this->validateAndNormalize($groupsInput, $visibilityInput);

        return $this->transactional(function () use ($actorId, $expectedVersion, $normalized): MenuFooterSaveResult {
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

                if ($normalized === MenuFooterCatalog::defaultEntries()) {
                    $resolved = $this->resolver->resolveStored($normalized, 0, false, null);

                    return new MenuFooterSaveResult(false, 0, $resolved);
                }

                $layout = MenuFooterLayout::createDefault($normalized, $freshActor, $now);
                try {
                    $this->layouts->insertDefault($layout, $normalized, $freshActor, $now);
                } catch (UniqueConstraintViolationException) {
                    throw MenuFooterLayoutException::conflict();
                }

                $this->recordAudit($freshActor, $layout->getId(), 1, $normalized);
                $this->entityManager->flush();

                $resolved = $this->resolver->resolveStored($normalized, 1, true, $now);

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
                        'key' => $item->definition->key,
                        'visible' => $item->configuredVisible,
                    ];
                }
                $currentNormalized[$groupKey] = $groupEntries;
            }

            if ($currentNormalized === $normalized) {
                return new MenuFooterSaveResult(false, $existing->getVersion(), $currentResolved);
            }

            $updated = $this->layouts->updateWithExpectedVersion(
                $existing,
                $normalized,
                $freshActor,
                $now,
                $expectedVersion,
            );
            if (!$updated) {
                throw MenuFooterLayoutException::conflict();
            }

            $newVersion = $expectedVersion + 1;
            $this->recordAudit($freshActor, $existing->getId(), $newVersion, $normalized);
            $this->entityManager->flush();

            $resolved = $this->resolver->resolveStored($normalized, $newVersion, true, $now);

            return new MenuFooterSaveResult(true, $newVersion, $resolved);
        });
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
            if (!\is_string($itemKey) || null === MenuFooterCatalog::findItem($itemKey)) {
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
            $submittedKeys = [];

            foreach ($submittedKeysRaw as $rawKey) {
                if (!\is_string($rawKey) || '' === $rawKey) {
                    throw MenuFooterLayoutException::invalid('Bilinmeyen veya geçersiz bağlantı kimliği gönderildi.');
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
                $submittedKeys[] = $rawKey;
            }

            if (\count($submittedKeys) !== \count($expectedItems)) {
                throw MenuFooterLayoutException::invalid(\sprintf(
                    '“%s” grubunda eksik bağlantı var; tüm kayıtlı öğeler gönderilmelidir.',
                    $groupDef->title,
                ));
            }

            $groupNormalized = [];
            foreach ($submittedKeys as $index => $itemKey) {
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

                $groupNormalized[] = [
                    'key' => $itemKey,
                    'visible' => $visible,
                ];
            }

            $normalized[$groupDef->key] = $groupNormalized;
        }

        return $normalized;
    }

    /**
     * @param array<string, list<array{key: string, visible: bool}>> $normalized
     */
    private function recordAudit(User $actor, Uuid $layoutId, int $version, array $normalized): void
    {
        $hiddenKeys = [];
        $visibleCount = 0;

        foreach ($normalized as $entries) {
            foreach ($entries as $entry) {
                if ($entry['visible']) {
                    ++$visibleCount;
                } else {
                    $hiddenKeys[] = $entry['key'];
                }
            }
        }

        $headerOrder = array_column($normalized[MenuFooterCatalog::GROUP_HEADER] ?? [], 'key');
        $exploreOrder = array_column($normalized[MenuFooterCatalog::GROUP_FOOTER_EXPLORE] ?? [], 'key');
        $guidanceOrder = array_column($normalized[MenuFooterCatalog::GROUP_FOOTER_GUIDANCE] ?? [], 'key');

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
            ],
        ), false);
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
