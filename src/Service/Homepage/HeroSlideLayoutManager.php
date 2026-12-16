<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Dto\SecurityAuditContext;
use App\Entity\HeroSlideLayout;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\HeroSlideLayoutException;
use App\Homepage\HeroButtonTargetCatalog;
use App\Homepage\HeroImageCatalog;
use App\Repository\HeroSlideLayoutRepository;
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
 * Validates and persists homepage hero slide changes under SuperAdmin-only fresh
 * DB authorization and optimistic version checking.
 *
 * Saving applies the new slide set atomically; resetting deletes the single
 * layout row so the code-defined default hero returns verbatim. Raw slide text
 * is never written to the audit log (keys and counts only).
 */
final class HeroSlideLayoutManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly HeroSlideLayoutRepository $layouts,
        private readonly HeroSlideLayoutResolver $resolver,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    public function save(
        Uuid $actorId,
        int $expectedVersion,
        mixed $slidesInput,
    ): HeroSlideSaveResult {
        if ($expectedVersion < 0) {
            throw HeroSlideLayoutException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        $normalized = $this->validateAndNormalize($slidesInput);

        return $this->transactional(function () use ($actorId, $expectedVersion, $normalized): HeroSlideSaveResult {
            $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
            if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                throw HeroSlideLayoutException::unauthorized();
            }

            $now = UtcInstant::ensure($this->clock->now());
            $existing = $this->layouts->findDefaultForUpdate();

            if (!$existing instanceof HeroSlideLayout) {
                if (0 !== $expectedVersion) {
                    throw HeroSlideLayoutException::conflict();
                }

                $layout = HeroSlideLayout::createDefault($normalized, $freshActor, $now);
                try {
                    $this->layouts->insertDefault($layout, $normalized, $freshActor, $now);
                } catch (UniqueConstraintViolationException) {
                    throw HeroSlideLayoutException::conflict();
                }

                $this->recordAudit($freshActor, $layout->getId(), 1, $normalized, false);
                $this->entityManager->flush();

                $resolved = $this->resolver->resolveStored($normalized, 1, true, $now);

                return new HeroSlideSaveResult(true, 1, $resolved);
            }

            if ($existing->getVersion() !== $expectedVersion) {
                throw HeroSlideLayoutException::conflict();
            }

            if ($existing->getSlidesConfig() === $normalized) {
                $resolved = $this->resolver->resolveStored(
                    $existing->getSlidesConfig(),
                    $existing->getVersion(),
                    true,
                    $existing->getUpdatedAt(),
                );

                return new HeroSlideSaveResult(false, $existing->getVersion(), $resolved);
            }

            $updated = $this->layouts->updateWithExpectedVersion(
                $existing,
                $normalized,
                $freshActor,
                $now,
                $expectedVersion,
            );
            if (!$updated) {
                throw HeroSlideLayoutException::conflict();
            }

            $newVersion = $expectedVersion + 1;
            $this->recordAudit($freshActor, $existing->getId(), $newVersion, $normalized, false);
            $this->entityManager->flush();

            $resolved = $this->resolver->resolveStored($normalized, $newVersion, true, $now);

            return new HeroSlideSaveResult(true, $newVersion, $resolved);
        });
    }

    public function resetToDefault(Uuid $actorId, int $expectedVersion): HeroSlideSaveResult
    {
        if ($expectedVersion < 0) {
            throw HeroSlideLayoutException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        return $this->transactional(function () use ($actorId, $expectedVersion): HeroSlideSaveResult {
            $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
            if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                throw HeroSlideLayoutException::unauthorized();
            }

            $existing = $this->layouts->findDefaultForUpdate();

            if (!$existing instanceof HeroSlideLayout) {
                if (0 !== $expectedVersion) {
                    throw HeroSlideLayoutException::conflict();
                }

                return new HeroSlideSaveResult(false, 0, $this->resolver->resolveStored([], 0, false, null));
            }

            if ($existing->getVersion() !== $expectedVersion) {
                throw HeroSlideLayoutException::conflict();
            }

            $deleted = $this->layouts->deleteWithExpectedVersion($existing, $expectedVersion);
            if (!$deleted) {
                throw HeroSlideLayoutException::conflict();
            }

            $this->recordAudit($freshActor, $existing->getId(), $expectedVersion, [], true);
            $this->entityManager->flush();

            return new HeroSlideSaveResult(true, 0, $this->resolver->resolveStored([], 0, false, null));
        });
    }

    /**
     * @return list<array{title: string, lead: string, image: string, button_target: string|null, button_label: string|null}>
     */
    private function validateAndNormalize(mixed $slidesInput): array
    {
        if (!\is_array($slidesInput)) {
            throw HeroSlideLayoutException::invalid('Slayt verileri eksik veya geçersiz.');
        }

        $slidesInput = array_values($slidesInput);
        if ([] === $slidesInput) {
            throw HeroSlideLayoutException::invalid('Vitrin boş bırakılamaz; en az bir slayt ekleyin. Varsayılan görünüme dönmek için “Varsayılana dön” işlemini kullanın.');
        }
        if (\count($slidesInput) > HeroSlideLayoutResolver::MAX_SLIDES) {
            throw HeroSlideLayoutException::invalid(\sprintf('Vitrin en fazla %d slayt içerebilir.', HeroSlideLayoutResolver::MAX_SLIDES));
        }

        $normalized = [];
        foreach ($slidesInput as $index => $entry) {
            $position = $index + 1;
            if (!\is_array($entry)) {
                throw HeroSlideLayoutException::invalid(\sprintf('%d. slayt verisi geçersiz.', $position));
            }

            $title = $this->plainText($entry['title'] ?? null, \sprintf('%d. slayt başlığı', $position), HeroSlideLayoutResolver::TITLE_MAX_LENGTH, true);
            $lead = $this->plainText($entry['lead'] ?? null, \sprintf('%d. slayt açıklaması', $position), HeroSlideLayoutResolver::LEAD_MAX_LENGTH, false);
            $buttonLabel = $this->plainText($entry['button_label'] ?? null, \sprintf('%d. slayt düğme etiketi', $position), HeroSlideLayoutResolver::BUTTON_LABEL_MAX_LENGTH, false);

            $imageKey = $entry['image'] ?? null;
            if (!\is_string($imageKey) || null === HeroImageCatalog::find($imageKey)) {
                throw HeroSlideLayoutException::invalid(\sprintf('%d. slayt için kayıtlı görsellerden birini seçin.', $position));
            }

            $buttonTarget = $entry['button_target'] ?? null;
            if ('' === $buttonTarget) {
                $buttonTarget = null;
            }
            if (null !== $buttonTarget && (!\is_string($buttonTarget) || null === HeroButtonTargetCatalog::find($buttonTarget))) {
                throw HeroSlideLayoutException::invalid(\sprintf('%d. slayt için kayıtlı düğme hedeflerinden birini seçin.', $position));
            }
            if (null === $buttonTarget && '' !== $buttonLabel) {
                throw HeroSlideLayoutException::invalid(\sprintf('%d. slayt için düğme etiketi yazıldı ancak hedef seçilmedi; önce hedef seçin veya etiketi temizleyin.', $position));
            }

            $normalized[] = [
                'title' => $title,
                'lead' => $lead,
                'image' => $imageKey,
                'button_target' => $buttonTarget,
                'button_label' => '' === $buttonLabel ? null : $buttonLabel,
            ];
        }

        return $normalized;
    }

    private function plainText(mixed $value, string $fieldLabel, int $maxLength, bool $required): string
    {
        if (null === $value) {
            $value = '';
        }
        if (!\is_string($value)) {
            throw HeroSlideLayoutException::invalid(\sprintf('%s düz metin olmalıdır.', ucfirst($fieldLabel)));
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            throw HeroSlideLayoutException::invalid(\sprintf('%s geçerli UTF-8 metin olmalıdır.', ucfirst($fieldLabel)));
        }

        $value = trim($value);
        if ('' === $value) {
            if ($required) {
                throw HeroSlideLayoutException::invalid(\sprintf('%s boş bırakılamaz.', ucfirst($fieldLabel)));
            }

            return '';
        }
        if (mb_strlen($value) > $maxLength) {
            throw HeroSlideLayoutException::invalid(\sprintf('%s en fazla %d karakter olabilir.', ucfirst($fieldLabel), $maxLength));
        }
        if (1 === preg_match('/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value)) {
            throw HeroSlideLayoutException::invalid(\sprintf('%s düz metin olmalıdır; HTML veya kontrol karakteri içeremez.', ucfirst($fieldLabel)));
        }

        return $value;
    }

    /**
     * @param list<array{title: string, lead: string, image: string, button_target: string|null, button_label: string|null}> $normalized
     */
    private function recordAudit(User $actor, Uuid $layoutId, int $version, array $normalized, bool $reset): void
    {
        $imageKeys = [];
        $buttonTargets = [];
        foreach ($normalized as $slide) {
            $imageKeys[] = $slide['image'];
            if (null !== $slide['button_target']) {
                $buttonTargets[] = $slide['button_target'];
            }
        }

        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::HeroSlidesUpdated,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'hero_slide_layout',
                'resource_id' => $layoutId->toRfc4122(),
                'version' => $version,
                'reset_to_default' => $reset,
                'slide_count' => \count($normalized),
                'image_keys' => $imageKeys,
                'button_targets' => $buttonTargets,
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
            } catch (HeroSlideLayoutException $e) {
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
