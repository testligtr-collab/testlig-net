<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Dto\SecurityAuditContext;
use App\Entity\HomepageSeoSettings;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\HomepageSeoSettingsException;
use App\Repository\HomepageSeoSettingsRepository;
use App\Security\AdminAuthorization;
use App\Seo\HomepageSocialImageCatalog;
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
 * Validates and persists homepage SEO/social metadata changes under
 * SuperAdmin-only fresh DB authorization and optimistic version checking.
 *
 * Saving applies the field set atomically; resetting deletes the single record
 * so today's code-default metadata returns verbatim. Raw title/description
 * text is never written to the audit log (field names and keys only).
 */
final class HomepageSeoSettingsManager
{
    /**
     * @var list<string>
     */
    private const FIELDS = ['title', 'description', 'social_title', 'social_description', 'social_image'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly HomepageSeoSettingsRepository $settings,
        private readonly HomepageSeoResolver $resolver,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param array<array-key, mixed> $fieldsInput raw form fields keyed by field name
     */
    public function save(
        Uuid $actorId,
        int $expectedVersion,
        array $fieldsInput,
    ): HomepageSeoSaveResult {
        if ($expectedVersion < 0) {
            throw HomepageSeoSettingsException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        $normalized = $this->validateAndNormalize($fieldsInput);

        return $this->transactional(function () use ($actorId, $expectedVersion, $normalized): HomepageSeoSaveResult {
            $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
            if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                throw HomepageSeoSettingsException::unauthorized();
            }

            $now = UtcInstant::ensure($this->clock->now());
            $existing = $this->settings->findDefaultForUpdate();

            if (!$existing instanceof HomepageSeoSettings) {
                if (0 !== $expectedVersion) {
                    throw HomepageSeoSettingsException::conflict();
                }

                $settings = HomepageSeoSettings::createDefault($normalized, $freshActor, $now);
                try {
                    $this->settings->insertDefault($settings, $normalized, $freshActor, $now);
                } catch (UniqueConstraintViolationException) {
                    throw HomepageSeoSettingsException::conflict();
                }

                $this->recordAudit($freshActor, $settings->getId(), 1, $this->changedFields(HomepageSeoResolver::emptyConfig(), $normalized), false);
                $this->entityManager->flush();

                $resolved = $this->resolver->resolveStored($normalized, 1, true, $now);

                return new HomepageSeoSaveResult(true, 1, $resolved);
            }

            if ($existing->getVersion() !== $expectedVersion) {
                throw HomepageSeoSettingsException::conflict();
            }

            if ($existing->getSeoConfig() === $normalized) {
                $resolved = $this->resolver->resolveStored(
                    $existing->getSeoConfig(),
                    $existing->getVersion(),
                    true,
                    $existing->getUpdatedAt(),
                );

                return new HomepageSeoSaveResult(false, $existing->getVersion(), $resolved);
            }

            $updated = $this->settings->updateWithExpectedVersion(
                $existing,
                $normalized,
                $freshActor,
                $now,
                $expectedVersion,
            );
            if (!$updated) {
                throw HomepageSeoSettingsException::conflict();
            }

            $newVersion = $expectedVersion + 1;
            $this->recordAudit($freshActor, $existing->getId(), $newVersion, $this->changedFields($existing->getSeoConfig(), $normalized), false);
            $this->entityManager->flush();

            $resolved = $this->resolver->resolveStored($normalized, $newVersion, true, $now);

            return new HomepageSeoSaveResult(true, $newVersion, $resolved);
        });
    }

    public function resetToDefault(Uuid $actorId, int $expectedVersion): HomepageSeoSaveResult
    {
        if ($expectedVersion < 0) {
            throw HomepageSeoSettingsException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        return $this->transactional(function () use ($actorId, $expectedVersion): HomepageSeoSaveResult {
            $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
            if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                throw HomepageSeoSettingsException::unauthorized();
            }

            $existing = $this->settings->findDefaultForUpdate();

            if (!$existing instanceof HomepageSeoSettings) {
                if (0 !== $expectedVersion) {
                    throw HomepageSeoSettingsException::conflict();
                }

                return new HomepageSeoSaveResult(false, 0, $this->resolver->resolveStored([], 0, false, null));
            }

            if ($existing->getVersion() !== $expectedVersion) {
                throw HomepageSeoSettingsException::conflict();
            }

            $deleted = $this->settings->deleteWithExpectedVersion($existing, $expectedVersion);
            if (!$deleted) {
                throw HomepageSeoSettingsException::conflict();
            }

            $this->recordAudit($freshActor, $existing->getId(), $expectedVersion, [], true);
            $this->entityManager->flush();

            return new HomepageSeoSaveResult(true, 0, $this->resolver->resolveStored([], 0, false, null));
        });
    }

    /**
     * @param array<array-key, mixed> $fieldsInput
     *
     * @return array{title: string, description: string, social_title: string, social_description: string, social_image: string}
     */
    private function validateAndNormalize(array $fieldsInput): array
    {
        $imageKey = $fieldsInput['social_image'] ?? null;
        if (!\is_string($imageKey) || null === HomepageSocialImageCatalog::find($imageKey)) {
            throw HomepageSeoSettingsException::invalid('Paylaşım görseli için kayıtlı yerel varlıklardan birini seçin.');
        }

        return [
            'title' => $this->plainText($fieldsInput['title'] ?? null, 'Arama başlığı', HomepageSeoResolver::TITLE_MAX_LENGTH),
            'description' => $this->plainText($fieldsInput['description'] ?? null, 'Meta açıklaması', HomepageSeoResolver::DESCRIPTION_MAX_LENGTH),
            'social_title' => $this->plainText($fieldsInput['social_title'] ?? null, 'Sosyal paylaşım başlığı', HomepageSeoResolver::SOCIAL_TITLE_MAX_LENGTH),
            'social_description' => $this->plainText($fieldsInput['social_description'] ?? null, 'Sosyal paylaşım açıklaması', HomepageSeoResolver::SOCIAL_DESCRIPTION_MAX_LENGTH),
            'social_image' => $imageKey,
        ];
    }

    private function plainText(mixed $value, string $fieldLabel, int $maxLength): string
    {
        if (null === $value) {
            $value = '';
        }
        if (!\is_string($value)) {
            throw HomepageSeoSettingsException::invalid(\sprintf('%s düz metin olmalıdır.', $fieldLabel));
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            throw HomepageSeoSettingsException::invalid(\sprintf('%s geçerli UTF-8 metin olmalıdır.', $fieldLabel));
        }

        $value = trim($value);
        if ('' === $value) {
            return '';
        }
        if (mb_strlen($value) > $maxLength) {
            throw HomepageSeoSettingsException::invalid(\sprintf('%s en fazla %d karakter olabilir.', $fieldLabel, $maxLength));
        }
        if (1 === preg_match('/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value)) {
            throw HomepageSeoSettingsException::invalid(\sprintf('%s düz metin olmalıdır; HTML veya kontrol karakteri içeremez.', $fieldLabel));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed>                                                                                           $previous
     * @param array{title: string, description: string, social_title: string, social_description: string, social_image: string} $next
     *
     * @return list<string>
     */
    private function changedFields(array $previous, array $next): array
    {
        $changed = [];
        foreach (self::FIELDS as $field) {
            $before = $previous[$field] ?? null;
            if (!\is_string($before) || $before !== $next[$field]) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * @param list<string> $changedFields
     */
    private function recordAudit(User $actor, Uuid $settingsId, int $version, array $changedFields, bool $reset): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::HomepageSeoUpdated,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'homepage_seo_settings',
                'resource_id' => $settingsId->toRfc4122(),
                'version' => $version,
                'reset_to_default' => $reset,
                'changed_fields' => $changedFields,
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
            } catch (HomepageSeoSettingsException $e) {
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
