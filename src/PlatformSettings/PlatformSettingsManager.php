<?php

declare(strict_types=1);

namespace App\PlatformSettings;

use App\Dto\SecurityAuditContext;
use App\Entity\PlatformSettings;
use App\Entity\SitePage;
use App\Entity\User;
use App\Enum\PlatformBannerTone;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SitePageStatus;
use App\Exception\PlatformSettingsException;
use App\FeatureFlag\FeatureFlag;
use App\Repository\PlatformSettingsRepository;
use App\Repository\SitePageRepository;
use App\Repository\StorageConnectionProbeRepository;
use App\Security\AdminAuthorization;
use App\Service\Admin\StorageConnectionTester;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use App\Turnstile\TurnstilePolicy;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Validates and persists platform settings (maintenance mode and site banner) under
 * SuperAdmin-only fresh DB authorization and optimistic version checking.
 *
 * Message and banner texts are never written to the audit log: only changed field
 * names, the version and the resulting maintenance on/off state. Feature flag changes add only the
 * flag keys that switched on or off.
 *
 * @phpstan-type Values array{maintenance_enabled: bool, maintenance_message: string, banner_enabled: bool, banner_text: string, banner_tone: string, banner_link_page_id: string, banner_starts_at: ?\DateTimeImmutable, banner_ends_at: ?\DateTimeImmutable, feature_flags: array<string, bool>, upload_storage_provider: ?string, image_storage_provider: ?string, backup_storage_provider: ?string}
 * @phpstan-type Submitted array{maintenance_enabled: bool, maintenance_message: string, banner_enabled: bool, banner_text: string, banner_tone: string, banner_link_page_id: string, banner_starts_at: ?\DateTimeImmutable, banner_ends_at: ?\DateTimeImmutable, feature_flags: array<string, bool>|null, upload_storage_provider: ?string, image_storage_provider: ?string, backup_storage_provider: ?string}
 */
final class PlatformSettingsManager
{
    /**
     * @var list<string>
     */
    private const FIELDS = [
        'maintenance_enabled',
        'maintenance_message',
        'banner_enabled',
        'banner_text',
        'banner_tone',
        'banner_link_page_id',
        'banner_starts_at',
        'banner_ends_at',
        'feature_flags',
        'upload_storage_provider',
        'image_storage_provider',
        'backup_storage_provider',
    ];

    public const DISPLAY_ZONE = 'Europe/Istanbul';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PlatformSettingsRepository $settings,
        private readonly PlatformSettingsProvider $provider,
        private readonly SitePageRepository $pages,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly FreshUserLoader $freshUsers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        private readonly UploadStorageProviderChoice $uploadChoice,
        private readonly StorageConnectionProbeRepository $probes,
        private readonly StorageConnectionTester $storageTester,
        private readonly TurnstilePolicy $turnstile,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input maintenance_enabled, maintenance_confirm, maintenance_message,
     *                                       banner_enabled, banner_text, banner_tone, banner_link_page_id,
     *                                       banner_starts_at, banner_ends_at (local Europe/Istanbul, Y-m-d\TH:i),
     *                                       feature_flags (list of ENABLED flag keys; null keeps the stored states),
     *                                       upload_storage_provider (local|bunny|r2; absent keeps the stored choice)
     */
    public function save(Uuid $actorId, int $expectedVersion, array $input): PlatformSettingsSaveResult
    {
        if ($expectedVersion < 0) {
            throw PlatformSettingsException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        $normalized = $this->validateAndNormalize($input);
        $confirm = $this->flag($input['maintenance_confirm'] ?? null);

        try {
            return $this->transactional(function () use ($actorId, $expectedVersion, $normalized, $confirm): PlatformSettingsSaveResult {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->adminAuthorization->canManagePlatformSettings($freshActor)) {
                    throw PlatformSettingsException::unauthorized();
                }

                $now = UtcInstant::ensure($this->clock->now());
                $row = $this->settings->fetchRowForUpdate();
                $existing = null === $row ? null : PlatformSettingsSnapshot::fromRow($row);

                if (null === $existing) {
                    if (0 !== $expectedVersion) {
                        throw PlatformSettingsException::conflict();
                    }
                } elseif ($existing->version !== $expectedVersion) {
                    throw PlatformSettingsException::conflict();
                }

                $wasMaintenance = $existing->maintenanceEnabled ?? false;
                if ($normalized['maintenance_enabled'] && !$wasMaintenance && !$confirm) {
                    throw PlatformSettingsException::invalid('Bakım modunu açmak için “Ziyaretçiler ve öğrenciler siteyi kullanamayacak, anladım” onay kutusunu işaretleyin.');
                }

                $stored = $this->valuesOf($existing ?? PlatformSettingsSnapshot::defaults());
                if ($normalized['banner_link_page_id'] !== $stored['banner_link_page_id']) {
                    $this->assertLinkPublishable($normalized['banner_link_page_id']);
                }

                // A submission without the feature switches keeps the stored states untouched.
                $values = array_merge($normalized, ['feature_flags' => $normalized['feature_flags'] ?? $stored['feature_flags']]);
                if (($values['feature_flags'][FeatureFlag::BotProtection->value] ?? false) && !$this->turnstile->keysReady()) {
                    throw PlatformSettingsException::invalid('Robot doğrulamasını açmak için anahtarları kaydet ve testi geç.');
                }
                $requestedProvider = $normalized['upload_storage_provider'];
                if (null === $requestedProvider) {
                    $values['upload_storage_provider'] = $stored['upload_storage_provider'];
                } else {
                    $this->assertProviderSelectable($requestedProvider);
                    $values['upload_storage_provider'] = $requestedProvider;
                }
                // Per file type (31.12.2026): images and backups; '' in the form means "same as documents" / "automatic".
                foreach (['image_storage_provider', 'backup_storage_provider'] as $field) {
                    $requested = $normalized[$field];
                    if (null === $requested) {
                        $values[$field] = $stored[$field];
                    } elseif ('' === $requested) {
                        $values[$field] = null;
                    } else {
                        if ('local' !== $requested && $requested !== $stored[$field]) {
                            $this->assertProviderSelectable($requested);
                        }
                        $values[$field] = $requested;
                    }
                }

                if (null === $existing) {
                    try {
                        $id = $this->settings->insert($values, $freshActor, $now);
                    } catch (UniqueConstraintViolationException) {
                        throw PlatformSettingsException::conflict();
                    }
                    $this->recordAudit($freshActor, $id, 1, $stored, $values, false);

                    return new PlatformSettingsSaveResult(true, 1, $this->provider->getFresh());
                }

                if ($this->sameValues($stored, $values)) {
                    return new PlatformSettingsSaveResult(false, $existing->version, $existing);
                }

                $id = $this->rowId($row);
                if (!$this->settings->updateWithExpectedVersion($id, $values, $freshActor, $now, $expectedVersion)) {
                    throw PlatformSettingsException::conflict();
                }

                $version = $expectedVersion + 1;
                $this->recordAudit($freshActor, $id, $version, $stored, $values, false);

                return new PlatformSettingsSaveResult(true, $version, $this->provider->getFresh());
            });
        } finally {
            $this->provider->invalidate();
        }
    }

    /**
     * Switches one feature flag, keeping every other stored setting as it is (used by the
     * "Giriş ve kayıt yöntemleri" screen). Same authorization, optimistic version check and audit as save().
     */
    public function setFeature(Uuid $actorId, int $expectedVersion, FeatureFlag $flag, bool $enabled): PlatformSettingsSaveResult
    {
        if ($expectedVersion < 0) {
            throw PlatformSettingsException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        try {
            return $this->transactional(function () use ($actorId, $expectedVersion, $flag, $enabled): PlatformSettingsSaveResult {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->adminAuthorization->canManagePlatformSettings($freshActor)) {
                    throw PlatformSettingsException::unauthorized();
                }

                $now = UtcInstant::ensure($this->clock->now());
                $row = $this->settings->fetchRowForUpdate();
                $existing = null === $row ? null : PlatformSettingsSnapshot::fromRow($row);
                if ((null === $existing && 0 !== $expectedVersion) || (null !== $existing && $existing->version !== $expectedVersion)) {
                    throw PlatformSettingsException::conflict();
                }

                $stored = $this->valuesOf($existing ?? PlatformSettingsSnapshot::defaults());
                $values = $stored;
                $values['feature_flags'][$flag->value] = $enabled;
                if (($values['feature_flags'][FeatureFlag::BotProtection->value] ?? false) && !$this->turnstile->keysReady()) {
                    throw PlatformSettingsException::invalid('Robot doğrulamasını açmak için anahtarları kaydet ve testi geç.');
                }

                if (null === $existing) {
                    try {
                        $id = $this->settings->insert($values, $freshActor, $now);
                    } catch (UniqueConstraintViolationException) {
                        throw PlatformSettingsException::conflict();
                    }
                    $this->recordAudit($freshActor, $id, 1, $stored, $values, false);

                    return new PlatformSettingsSaveResult(true, 1, $this->provider->getFresh());
                }
                if ($this->sameValues($stored, $values)) {
                    return new PlatformSettingsSaveResult(false, $existing->version, $existing);
                }
                $id = $this->rowId($row);
                if (!$this->settings->updateWithExpectedVersion($id, $values, $freshActor, $now, $expectedVersion)) {
                    throw PlatformSettingsException::conflict();
                }
                $version = $expectedVersion + 1;
                $this->recordAudit($freshActor, $id, $version, $stored, $values, false);

                return new PlatformSettingsSaveResult(true, $version, $this->provider->getFresh());
            });
        } finally {
            $this->provider->invalidate();
        }
    }

    public function resetToDefault(Uuid $actorId, int $expectedVersion): PlatformSettingsSaveResult
    {
        if ($expectedVersion < 0) {
            throw PlatformSettingsException::invalid('Form sürüm bilgisi geçersiz; sayfayı yenileyip tekrar deneyin.');
        }

        try {
            return $this->transactional(function () use ($actorId, $expectedVersion): PlatformSettingsSaveResult {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->adminAuthorization->canManagePlatformSettings($freshActor)) {
                    throw PlatformSettingsException::unauthorized();
                }

                $row = $this->settings->fetchRowForUpdate();
                if (null === $row) {
                    if (0 !== $expectedVersion) {
                        throw PlatformSettingsException::conflict();
                    }

                    return new PlatformSettingsSaveResult(false, 0, PlatformSettingsSnapshot::defaults());
                }

                $existing = PlatformSettingsSnapshot::fromRow($row);
                if ($existing->version !== $expectedVersion) {
                    throw PlatformSettingsException::conflict();
                }

                $id = $this->rowId($row);
                if (!$this->settings->deleteWithExpectedVersion($id, $expectedVersion)) {
                    throw PlatformSettingsException::conflict();
                }

                $this->recordAudit(
                    $freshActor,
                    $id,
                    $expectedVersion + 1,
                    $this->valuesOf($existing),
                    $this->valuesOf(PlatformSettingsSnapshot::defaults()),
                    true,
                );

                return new PlatformSettingsSaveResult(true, 0, PlatformSettingsSnapshot::defaults());
            });
        } finally {
            $this->provider->invalidate();
        }
    }

    /**
     * @param array<array-key, mixed> $input
     *
     * @return Submitted
     */
    private function validateAndNormalize(array $input): array
    {
        $bannerEnabled = $this->flag($input['banner_enabled'] ?? null);
        $bannerText = $this->plainText($input['banner_text'] ?? null, 'Duyuru metni', PlatformSettings::BANNER_TEXT_MAX);
        if ($bannerEnabled && '' === $bannerText) {
            throw PlatformSettingsException::invalid('Duyuru şeridini açmak için duyuru metni yazın.');
        }

        $toneRaw = $input['banner_tone'] ?? PlatformBannerTone::Info->value;
        $tone = \is_string($toneRaw) ? PlatformBannerTone::tryFrom($toneRaw) : null;
        if (null === $tone) {
            throw PlatformSettingsException::invalid('Duyuru tonu geçersiz.');
        }

        $linkRaw = $input['banner_link_page_id'] ?? '';
        if (!\is_string($linkRaw)) {
            throw PlatformSettingsException::invalid('Bağlantı sayfası geçersiz.');
        }
        $link = trim($linkRaw);
        if ('' !== $link) {
            if (!Uuid::isValid($link)) {
                throw PlatformSettingsException::invalid('Bağlantı sayfası geçersiz.');
            }
            $link = Uuid::fromString($link)->toRfc4122();
        }

        $starts = $this->localInstant($input['banner_starts_at'] ?? null, 'Başlangıç zamanı');
        $ends = $this->localInstant($input['banner_ends_at'] ?? null, 'Bitiş zamanı');
        if (null !== $starts && null !== $ends && $ends <= $starts) {
            throw PlatformSettingsException::invalid('Bitiş zamanı başlangıç zamanından sonra olmalıdır.');
        }

        return [
            'maintenance_enabled' => $this->flag($input['maintenance_enabled'] ?? null),
            'maintenance_message' => $this->plainText($input['maintenance_message'] ?? null, 'Bakım mesajı', PlatformSettings::MAINTENANCE_MESSAGE_MAX),
            'banner_enabled' => $bannerEnabled,
            'banner_text' => $bannerText,
            'banner_tone' => $tone->value,
            'banner_link_page_id' => $link,
            'banner_starts_at' => $starts,
            'banner_ends_at' => $ends,
            'feature_flags' => $this->featureFlagsInput($input['feature_flags'] ?? null),
            'upload_storage_provider' => $this->providerInput($input),
            'image_storage_provider' => $this->typedProviderInput($input, 'image_storage_provider'),
            'backup_storage_provider' => $this->typedProviderInput($input, 'backup_storage_provider'),
        ];
    }

    /**
     * @param array<array-key, mixed> $input
     */
    private function providerInput(array $input): ?string
    {
        if (!\array_key_exists('upload_storage_provider', $input) || null === $input['upload_storage_provider']) {
            return null;
        }
        if (!\is_string($input['upload_storage_provider'])) {
            throw PlatformSettingsException::invalid('Depolama seçimi geçersiz.');
        }
        $provider = PlatformSettingsSnapshot::parseUploadProvider($input['upload_storage_provider']);
        if (null === $provider) {
            throw PlatformSettingsException::invalid('Depolama seçimi geçersiz.');
        }

        return $provider;
    }

    /**
     * Absent = keep stored; '' = follow the default; otherwise local|bunny|r2.
     *
     * @param array<array-key, mixed> $input
     */
    private function typedProviderInput(array $input, string $field): ?string
    {
        if (!\array_key_exists($field, $input) || null === $input[$field]) {
            return null;
        }
        if (!\is_string($input[$field])) {
            throw PlatformSettingsException::invalid('Depolama seçimi geçersiz.');
        }
        if ('' === trim($input[$field])) {
            return '';
        }
        $provider = PlatformSettingsSnapshot::parseUploadProvider($input[$field]);
        if (null === $provider) {
            throw PlatformSettingsException::invalid('Depolama seçimi geçersiz.');
        }

        return $provider;
    }

    private function assertProviderSelectable(string $provider): void
    {
        if ($provider === $this->uploadChoice->forDocuments()) {
            return;
        }
        if (!$this->storageTester->isConfigured($provider)) {
            throw PlatformSettingsException::invalid('Bu depolama henüz kurulu değil. Sunucu ayarı tamamlanmadan seçilemez.');
        }
        if (!$this->probes->succeeded($provider)) {
            throw PlatformSettingsException::invalid('Bu depolamayı seçmeden önce bağlantı testinin geçmesi gerekir.');
        }
    }

    /**
     * @return array<string, bool>|null null when the submission carried no feature switches (keep stored states)
     */
    private function featureFlagsInput(mixed $value): ?array
    {
        if (null === $value) {
            return null;
        }
        if (!\is_array($value)) {
            throw PlatformSettingsException::invalid('Özellik anahtarları geçersiz.');
        }

        $enabled = [];
        foreach ($value as $key) {
            if (!\is_string($key)) {
                throw PlatformSettingsException::invalid('Özellik anahtarları geçersiz.');
            }
            $enabled[$key] = true;
        }

        // Unknown keys are dropped; every known flag gets an explicit state.
        $flags = [];
        foreach (FeatureFlag::cases() as $flag) {
            $flags[$flag->value] = isset($enabled[$flag->value]);
        }

        return $flags;
    }

    private function flag(mixed $value): bool
    {
        return \in_array($value, [true, 1, '1', 'on', 'true'], true);
    }

    private function localInstant(mixed $value, string $label): ?\DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw PlatformSettingsException::invalid(\sprintf('%s geçersiz.', $label));
        }
        $value = trim($value);
        $zone = new \DateTimeZone(self::DISPLAY_ZONE);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $zone);
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $parsed || (\is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $parsed->format('Y-m-d\TH:i') !== $value) {
            throw PlatformSettingsException::invalid(\sprintf('%s geçerli bir tarih ve saat olmalıdır.', $label));
        }

        return UtcInstant::ensure($parsed);
    }

    private function plainText(mixed $value, string $fieldLabel, int $maxLength): string
    {
        if (null === $value) {
            return '';
        }
        if (!\is_string($value)) {
            throw PlatformSettingsException::invalid(\sprintf('%s düz metin olmalıdır.', $fieldLabel));
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw PlatformSettingsException::invalid(\sprintf('%s geçerli UTF-8 metin olmalıdır.', $fieldLabel));
        }

        $value = trim($value);
        if ('' === $value) {
            return '';
        }
        if (mb_strlen($value) > $maxLength) {
            throw PlatformSettingsException::invalid(\sprintf('%s en fazla %d karakter olabilir.', $fieldLabel, $maxLength));
        }
        if (1 === preg_match('/[<>\x00-\x08\x0A-\x1F\x7F]/u', $value)) {
            throw PlatformSettingsException::invalid(\sprintf('%s tek satırlık düz metin olmalıdır; HTML veya kontrol karakteri içeremez.', $fieldLabel));
        }

        return $value;
    }

    private function assertLinkPublishable(string $pageId): void
    {
        if ('' === $pageId) {
            return;
        }

        $loaded = $this->pages->findByIdsForUpdate([Uuid::fromString($pageId)]);
        $page = $loaded[$pageId] ?? null;
        if (!$page instanceof SitePage) {
            throw PlatformSettingsException::invalid('Seçilen bağlantı sayfası bulunamadı; sayfayı yenileyip tekrar deneyin.');
        }
        if (SitePageStatus::Published !== $page->getStatus()) {
            throw PlatformSettingsException::invalid(\sprintf(
                '“%s” sayfası yayında olmadığı için duyuru bağlantısı olarak kaydedilemez. Önce sayfayı yayımlayın veya seçimi temizleyin.',
                $page->getTitle(),
            ));
        }
    }

    /**
     * @return Values
     */
    private function valuesOf(PlatformSettingsSnapshot $snapshot): array
    {
        return [
            'maintenance_enabled' => $snapshot->maintenanceEnabled,
            'maintenance_message' => $snapshot->maintenanceMessage,
            'banner_enabled' => $snapshot->bannerEnabled,
            'banner_text' => $snapshot->bannerText,
            'banner_tone' => $snapshot->bannerTone->value,
            'banner_link_page_id' => $snapshot->bannerLinkPageId ?? '',
            'banner_starts_at' => $snapshot->bannerStartsAt,
            'banner_ends_at' => $snapshot->bannerEndsAt,
            'feature_flags' => $this->flagStatesOf($snapshot),
            'upload_storage_provider' => $snapshot->uploadStorageProvider,
            'image_storage_provider' => $snapshot->imageStorageProvider,
            'backup_storage_provider' => $snapshot->backupStorageProvider,
        ];
    }

    /**
     * @return array<string, bool> an explicit state for every known flag, in enum order
     */
    private function flagStatesOf(PlatformSettingsSnapshot $snapshot): array
    {
        $states = [];
        foreach (FeatureFlag::cases() as $flag) {
            $states[$flag->value] = $snapshot->isFeatureEnabled($flag);
        }

        return $states;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function sameValues(array $a, array $b): bool
    {
        return [] === $this->changedFields($a, $b);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string>
     */
    private function changedFields(array $before, array $after): array
    {
        $changed = [];
        foreach (self::FIELDS as $field) {
            $x = $before[$field] ?? null;
            $y = $after[$field] ?? null;
            if ($x instanceof \DateTimeInterface || $y instanceof \DateTimeInterface) {
                $x = $x instanceof \DateTimeInterface ? $x->getTimestamp() : null;
                $y = $y instanceof \DateTimeInterface ? $y->getTimestamp() : null;
            }
            if ($x !== $y) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowId(array $row): Uuid
    {
        $raw = $row['id'];
        \assert(\is_string($raw));

        return Uuid::fromBinary($raw);
    }

    /**
     * @param Values $before
     * @param Values $after
     */
    private function recordAudit(User $actor, Uuid $settingsId, int $version, array $before, array $after, bool $reset): void
    {
        $enabled = [];
        $disabled = [];
        foreach (FeatureFlag::cases() as $flag) {
            $was = $before['feature_flags'][$flag->value] ?? $flag->defaultEnabled();
            $is = $after['feature_flags'][$flag->value] ?? $flag->defaultEnabled();
            if ($was !== $is) {
                if ($is) {
                    $enabled[] = $flag->value;
                } else {
                    $disabled[] = $flag->value;
                }
            }
        }

        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::PlatformSettingsUpdated,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'platform_settings',
                'resource_id' => $settingsId->toRfc4122(),
                'version' => $version,
                'reset_to_default' => $reset,
                'changed_fields' => $this->changedFields($before, $after),
                'maintenance_enabled' => $after['maintenance_enabled'],
                'feature_flags_enabled' => $enabled,
                'feature_flags_disabled' => $disabled,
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
            } catch (PlatformSettingsException $e) {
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
