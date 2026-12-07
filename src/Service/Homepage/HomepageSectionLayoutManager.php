<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Dto\SecurityAuditContext;
use App\Entity\HomepageSectionLayout;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\HomepageSectionLayoutException;
use App\Homepage\HomepageSectionCatalog;
use App\Homepage\HomepageSectionDefinition;
use App\Repository\HomepageSectionLayoutRepository;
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
 * Validates and persists homepage section ordering and visibility changes under
 * SuperAdmin-only fresh DB authorization and optimistic version checking.
 */
final class HomepageSectionLayoutManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly HomepageSectionLayoutRepository $layouts,
        private readonly HomepageSectionLayoutResolver $resolver,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    public function save(
        Uuid $actorId,
        int $expectedVersion,
        mixed $orderedKeysInput,
        mixed $visibilityInput,
    ): HomepageSectionSaveResult {
        if ($expectedVersion < 0) {
            throw HomepageSectionLayoutException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        $normalized = $this->validateAndNormalize($orderedKeysInput, $visibilityInput);

        return $this->transactional(function () use ($actorId, $expectedVersion, $normalized): HomepageSectionSaveResult {
            $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
            if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                throw HomepageSectionLayoutException::unauthorized();
            }

            $now = UtcInstant::ensure($this->clock->now());
            $existing = $this->layouts->findDefaultForUpdate();

            if (!$existing instanceof HomepageSectionLayout) {
                if (0 !== $expectedVersion) {
                    throw HomepageSectionLayoutException::conflict();
                }

                if ($normalized === HomepageSectionCatalog::defaultEntries()) {
                    $resolved = $this->resolver->resolveStored($normalized, 0, false, null);

                    return new HomepageSectionSaveResult(false, 0, $resolved);
                }

                $layout = HomepageSectionLayout::createDefault($normalized, $freshActor, $now);
                try {
                    $this->entityManager->persist($layout);
                    $this->entityManager->flush();
                } catch (UniqueConstraintViolationException) {
                    throw HomepageSectionLayoutException::conflict();
                }

                $this->recordAudit($freshActor, $layout->getId(), 1, $normalized);
                $this->entityManager->flush();

                $resolved = $this->resolver->resolveStored($normalized, 1, true, $now);

                return new HomepageSectionSaveResult(true, 1, $resolved);
            }

            if ($existing->getVersion() !== $expectedVersion) {
                throw HomepageSectionLayoutException::conflict();
            }

            $currentResolved = $this->resolver->resolveStored(
                $existing->getSectionsConfig(),
                $existing->getVersion(),
                true,
                $existing->getUpdatedAt(),
            );
            $currentNormalized = [];
            foreach ($currentResolved->sections as $item) {
                $currentNormalized[] = [
                    'key' => $item->key,
                    'visible' => $item->visible,
                ];
            }

            if ($currentNormalized === $normalized) {
                return new HomepageSectionSaveResult(false, $existing->getVersion(), $currentResolved);
            }

            $updated = $this->layouts->updateWithExpectedVersion(
                $existing,
                $normalized,
                $freshActor,
                $now,
                $expectedVersion,
            );
            if (!$updated) {
                throw HomepageSectionLayoutException::conflict();
            }

            $newVersion = $expectedVersion + 1;
            $this->recordAudit($freshActor, $existing->getId(), $newVersion, $normalized);
            $this->entityManager->flush();

            $resolved = $this->resolver->resolveStored($normalized, $newVersion, true, $now);

            return new HomepageSectionSaveResult(true, $newVersion, $resolved);
        });
    }

    /**
     * @return list<array{key: string, visible: bool}>
     */
    private function validateAndNormalize(mixed $orderedKeysInput, mixed $visibilityInput): array
    {
        if (!\is_array($orderedKeysInput) || !\is_array($visibilityInput)) {
            throw HomepageSectionLayoutException::invalid('Ana sayfa bölüm sıralama ve görünürlük verileri eksik veya geçersiz.');
        }

        $catalogKeys = HomepageSectionCatalog::keys();
        $orderedKeys = [];
        $seen = [];

        foreach ($orderedKeysInput as $rawKey) {
            if (!\is_string($rawKey) || '' === $rawKey) {
                throw HomepageSectionLayoutException::invalid('Bilinmeyen veya geçersiz bölüm kimliği gönderildi.');
            }
            if (null === HomepageSectionCatalog::find($rawKey)) {
                throw HomepageSectionLayoutException::invalid('Bilinmeyen bölüm kimliği gönderildi.');
            }
            if (isset($seen[$rawKey])) {
                throw HomepageSectionLayoutException::invalid('Yinelenen bölüm kimliği gönderildi.');
            }
            $seen[$rawKey] = true;
            $orderedKeys[] = $rawKey;
        }

        if (\count($orderedKeys) !== \count($catalogKeys)) {
            throw HomepageSectionLayoutException::invalid('Eksik bölüm kimliği var; tüm kayıtlı ana sayfa bölümleri gönderilmelidir.');
        }

        if (
            HomepageSectionCatalog::KEY_HERO !== $orderedKeys[0]
            || HomepageSectionCatalog::KEY_CLOSING !== $orderedKeys[\count($orderedKeys) - 1]
        ) {
            throw HomepageSectionLayoutException::invalid('Sabit konumda tutulması gereken Üst kapak (Hero) ve Alt kapanış bölümlerinin sırası değiştirilemez.');
        }

        foreach ($visibilityInput as $key => $rawValue) {
            if (!\is_string($key) || null === HomepageSectionCatalog::find($key)) {
                throw HomepageSectionLayoutException::invalid('Görünürlük bilgisinde bilinmeyen bölüm kimliği var.');
            }
        }

        $normalized = [];
        foreach ($orderedKeys as $key) {
            if (!\array_key_exists($key, $visibilityInput)) {
                throw HomepageSectionLayoutException::invalid('Tüm bölümler için görünürlük değeri gönderilmelidir.');
            }
            $rawVisibility = $visibilityInput[$key];
            if ('1' === $rawVisibility || true === $rawVisibility) {
                $visible = true;
            } elseif ('0' === $rawVisibility || false === $rawVisibility) {
                $visible = false;
            } else {
                throw HomepageSectionLayoutException::invalid('Geçersiz görünürlük değeri gönderildi.');
            }

            $definition = HomepageSectionCatalog::find($key);
            if (!$definition instanceof HomepageSectionDefinition) {
                throw HomepageSectionLayoutException::invalid('Bilinmeyen bölüm kimliği gönderildi.');
            }
            if (!$definition->canHide && !$visible) {
                throw HomepageSectionLayoutException::invalid(\sprintf(
                    '“%s” bölümü sabit veya site içi bağlantılar tarafından hedeflendiği için gizlenemez.',
                    $definition->title,
                ));
            }

            $normalized[] = [
                'key' => $key,
                'visible' => $visible,
            ];
        }

        return $normalized;
    }

    /**
     * @param list<array{key: string, visible: bool}> $normalized
     */
    private function recordAudit(User $actor, Uuid $layoutId, int $version, array $normalized): void
    {
        $order = [];
        $hidden = [];
        $visibleCount = 0;

        foreach ($normalized as $entry) {
            $order[] = $entry['key'];
            if ($entry['visible']) {
                ++$visibleCount;
            } else {
                $hidden[] = $entry['key'];
            }
        }

        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::HomepageSectionsUpdated,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'homepage_section_layout',
                'resource_id' => $layoutId->toRfc4122(),
                'version' => $version,
                'section_order' => $order,
                'hidden_section_keys' => $hidden,
                'visible_section_count' => $visibleCount,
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
            } catch (HomepageSectionLayoutException $e) {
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
