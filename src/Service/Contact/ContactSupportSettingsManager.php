<?php

declare(strict_types=1);

namespace App\Service\Contact;

use App\Dto\SecurityAuditContext;
use App\Entity\ContactSupportSettings;
use App\Entity\SitePage;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SitePageStatus;
use App\Exception\ContactSupportSettingsException;
use App\Repository\ContactSupportSettingsRepository;
use App\Repository\SitePageRepository;
use App\Security\AdminAuthorization;
use App\Service\EmailNormalizer;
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
 * Validates and persists public contact/support channel settings under
 * SuperAdmin-only fresh DB authorization and optimistic version checking.
 *
 * Raw support email and description text are never written to the audit log
 * (field names and version only). SMTP and account email flows are untouched.
 */
final class ContactSupportSettingsManager
{
    /**
     * @var list<string>
     */
    private const FIELDS = ['support_email', 'description', 'help_page_id'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ContactSupportSettingsRepository $settings,
        private readonly ContactSupportResolver $resolver,
        private readonly SitePageRepository $pages,
        private readonly EmailNormalizer $emailNormalizer,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param array<array-key, mixed> $fieldsInput
     */
    public function save(
        Uuid $actorId,
        int $expectedVersion,
        array $fieldsInput,
    ): ContactSupportSaveResult {
        if ($expectedVersion < 0) {
            throw ContactSupportSettingsException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        $normalized = $this->validateAndNormalize($fieldsInput);

        return $this->transactional(function () use ($actorId, $expectedVersion, $normalized): ContactSupportSaveResult {
            $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
            if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                throw ContactSupportSettingsException::unauthorized();
            }

            $this->assertHelpPagePublishable($normalized['help_page_id']);

            $now = UtcInstant::ensure($this->clock->now());
            $existing = $this->settings->findDefaultForUpdate();

            if (!$existing instanceof ContactSupportSettings) {
                if (0 !== $expectedVersion) {
                    throw ContactSupportSettingsException::conflict();
                }

                $settings = ContactSupportSettings::createDefault($normalized, $freshActor, $now);
                try {
                    $this->settings->insertDefault($settings, $normalized, $freshActor, $now);
                } catch (UniqueConstraintViolationException) {
                    throw ContactSupportSettingsException::conflict();
                }

                $this->recordAudit($freshActor, $settings->getId(), 1, $this->changedFields(ContactSupportResolver::emptyConfig(), $normalized), false);
                $this->entityManager->flush();

                $resolved = $this->resolver->resolveStored($normalized, 1, true, $now);

                return new ContactSupportSaveResult(true, 1, $resolved);
            }

            if ($existing->getVersion() !== $expectedVersion) {
                throw ContactSupportSettingsException::conflict();
            }

            if ($existing->getContactConfig() === $normalized) {
                $resolved = $this->resolver->resolveStored(
                    $existing->getContactConfig(),
                    $existing->getVersion(),
                    true,
                    $existing->getUpdatedAt(),
                );

                return new ContactSupportSaveResult(false, $existing->getVersion(), $resolved);
            }

            $updated = $this->settings->updateWithExpectedVersion(
                $existing,
                $normalized,
                $freshActor,
                $now,
                $expectedVersion,
            );
            if (!$updated) {
                throw ContactSupportSettingsException::conflict();
            }

            $newVersion = $expectedVersion + 1;
            $this->recordAudit($freshActor, $existing->getId(), $newVersion, $this->changedFields($existing->getContactConfig(), $normalized), false);
            $this->entityManager->flush();

            $resolved = $this->resolver->resolveStored($normalized, $newVersion, true, $now);

            return new ContactSupportSaveResult(true, $newVersion, $resolved);
        });
    }

    public function resetToDefault(Uuid $actorId, int $expectedVersion): ContactSupportSaveResult
    {
        if ($expectedVersion < 0) {
            throw ContactSupportSettingsException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        return $this->transactional(function () use ($actorId, $expectedVersion): ContactSupportSaveResult {
            $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
            if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                throw ContactSupportSettingsException::unauthorized();
            }

            $existing = $this->settings->findDefaultForUpdate();

            if (!$existing instanceof ContactSupportSettings) {
                if (0 !== $expectedVersion) {
                    throw ContactSupportSettingsException::conflict();
                }

                return new ContactSupportSaveResult(false, 0, $this->resolver->resolveStored([], 0, false, null));
            }

            if ($existing->getVersion() !== $expectedVersion) {
                throw ContactSupportSettingsException::conflict();
            }

            $deleted = $this->settings->deleteWithExpectedVersion($existing, $expectedVersion);
            if (!$deleted) {
                throw ContactSupportSettingsException::conflict();
            }

            $this->recordAudit($freshActor, $existing->getId(), $expectedVersion, [], true);
            $this->entityManager->flush();

            return new ContactSupportSaveResult(true, 0, $this->resolver->resolveStored([], 0, false, null));
        });
    }

    /**
     * @param array<array-key, mixed> $fieldsInput
     *
     * @return array{support_email: string, description: string, help_page_id: string}
     */
    private function validateAndNormalize(array $fieldsInput): array
    {
        return [
            'support_email' => $this->normalizeEmail($fieldsInput['support_email'] ?? null),
            'description' => $this->plainText($fieldsInput['description'] ?? null, 'Destek açıklaması', ContactSupportResolver::DESCRIPTION_MAX_LENGTH),
            'help_page_id' => $this->normalizeHelpPageId($fieldsInput['help_page_id'] ?? null),
        ];
    }

    private function normalizeEmail(mixed $value): string
    {
        if (null === $value) {
            $value = '';
        }
        if (!\is_string($value)) {
            throw ContactSupportSettingsException::invalid('Destek e-posta adresi düz metin olmalıdır.');
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw ContactSupportSettingsException::invalid('Destek e-posta adresi geçerli UTF-8 metin olmalıdır.');
        }

        $value = trim($value);
        if ('' === $value) {
            return '';
        }

        if (1 === preg_match('/[\s,;<>"\'\\\\?#&]|mailto:|:\/\//i', $value)) {
            throw ContactSupportSettingsException::invalid('Destek e-posta adresi tek bir adres olmalıdır; satır sonu, birden çok alıcı, mailto parametresi, HTML veya serbest URL kabul edilmez.');
        }

        try {
            return $this->emailNormalizer->normalize($value);
        } catch (\InvalidArgumentException) {
            throw ContactSupportSettingsException::invalid('Destek e-posta adresi geçerli bir e-posta olmalıdır.');
        }
    }

    private function normalizeHelpPageId(mixed $value): string
    {
        if (null === $value) {
            $value = '';
        }
        if (!\is_string($value)) {
            throw ContactSupportSettingsException::invalid('Yardım sayfası seçimi geçersiz.');
        }

        $value = trim($value);
        if ('' === $value) {
            return '';
        }

        try {
            return Uuid::fromString($value)->toRfc4122();
        } catch (\InvalidArgumentException) {
            throw ContactSupportSettingsException::invalid('Yardım sayfası seçimi geçersiz; yalnız yayındaki bir CMS sayfası seçilebilir.');
        }
    }

    private function assertHelpPagePublishable(string $helpPageId): void
    {
        if ('' === $helpPageId) {
            return;
        }

        $pageId = Uuid::fromString($helpPageId);
        $loaded = $this->pages->findByIdsForUpdate([$pageId]);
        $page = $loaded[$helpPageId] ?? null;
        if (!$page instanceof SitePage) {
            throw ContactSupportSettingsException::invalid('Seçilen yardım sayfası bulunamadı; sayfayı yenileyip tekrar deneyin.');
        }
        if (SitePageStatus::Published !== $page->getStatus()) {
            throw ContactSupportSettingsException::invalid(\sprintf(
                '“%s” sayfası yayında olmadığı için yardım bağlantısı olarak kaydedilemez. Önce sayfayı yayımlayın veya seçimi temizleyin.',
                $page->getTitle(),
            ));
        }
    }

    private function plainText(mixed $value, string $fieldLabel, int $maxLength): string
    {
        if (null === $value) {
            $value = '';
        }
        if (!\is_string($value)) {
            throw ContactSupportSettingsException::invalid(\sprintf('%s düz metin olmalıdır.', $fieldLabel));
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            throw ContactSupportSettingsException::invalid(\sprintf('%s geçerli UTF-8 metin olmalıdır.', $fieldLabel));
        }

        $value = trim($value);
        if ('' === $value) {
            return '';
        }
        if (mb_strlen($value) > $maxLength) {
            throw ContactSupportSettingsException::invalid(\sprintf('%s en fazla %d karakter olabilir.', $fieldLabel, $maxLength));
        }
        if (1 === preg_match('/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value)) {
            throw ContactSupportSettingsException::invalid(\sprintf('%s düz metin olmalıdır; HTML veya kontrol karakteri içeremez.', $fieldLabel));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed>                                                    $previous
     * @param array{support_email: string, description: string, help_page_id: string} $next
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
            action: SecurityAuditAction::ContactSupportUpdated,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'contact_support_settings',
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
            } catch (ContactSupportSettingsException $e) {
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
