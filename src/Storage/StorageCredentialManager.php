<?php

declare(strict_types=1);

namespace App\Storage;

use App\Dto\SecurityAuditContext;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\PlatformSettingsException;
use App\LearningContent\Document\BunnyStorageConfiguration;
use App\LearningContent\Document\R2Configuration;
use App\PlatformSettings\UploadStorageProviderChoice;
use App\Repository\StorageConnectionProbeRepository;
use App\Repository\StorageCredentialRepository;
use App\Security\AdminAuthorization;
use App\Service\Admin\StorageConnectionTester;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\LockMode;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * Saves and removes encrypted storage credentials after password re-check and a live probe.
 * Secrets never enter audit metadata, mail, or exception messages.
 */
final class StorageCredentialManager
{
    public function __construct(
        private readonly FreshUserLoader $freshUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly StorageCredentialRepository $credentials,
        private readonly StorageCredentialCipher $cipher,
        private readonly StorageCredentialSource $source,
        private readonly StorageConnectionTester $tester,
        private readonly StorageConnectionProbeRepository $probes,
        private readonly UploadStorageProviderChoice $uploadChoice,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly StorageCredentialMailer $mailer,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.admin_storage_credential_reauth')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    /**
     * @param array<string, string> $submitted
     */
    public function save(Uuid $actorId, string $provider, array $submitted, string $password): void
    {
        $provider = $this->requireProvider($provider);
        $actor = $this->reauthenticate($actorId, $password);
        $fields = $this->candidateFields($provider, $submitted);
        $this->assertCandidateReady($provider, $fields);

        if (!$this->tester->probeCandidate($provider, $fields)) {
            throw PlatformSettingsException::invalid('Bağlantı kurulamadı, bilgileri kontrol et');
        }

        $now = UtcInstant::ensure($this->clock->now());
        $version = $this->credentials->nextVersion($provider);
        $rows = [];
        $last4 = '';
        foreach ($fields as $name => $value) {
            $secret = $this->isSecret($provider, $name);
            $fieldLast4 = $secret ? $this->cipher->last4($value) : null;
            if ($secret && '' === $last4) {
                $last4 = $fieldLast4 ?? '';
            }
            if ('secret_access_key' === $name && null !== $fieldLast4) {
                $last4 = $fieldLast4;
            }
            $rows[] = [
                'field_name' => $name,
                'encrypted_value' => $this->cipher->encrypt($value),
                'last4' => $fieldLast4,
            ];
        }

        $this->credentials->replaceProvider($provider, $rows, $version, $actor->getId(), $now);
        $this->source->invalidate();
        $this->probes->record($provider, true, $now);
        $this->audit($actor, $provider, 'saved', $last4, SecurityAuditOutcome::Success);
        $this->mailer->notify($actor, $provider, 'kaydedildi', $now);
    }

    public function remove(Uuid $actorId, string $provider, string $password, bool $confirmed): void
    {
        $provider = $this->requireProvider($provider);
        $actor = $this->reauthenticate($actorId, $password);
        if (!$confirmed) {
            throw PlatformSettingsException::invalid('Bağlantı bilgilerini kaldırmak için onayı işaretle.');
        }
        if ($this->isSelectedForNewFiles($provider)) {
            throw PlatformSettingsException::invalid('Önce başka bir depolama seç');
        }
        if (!$this->credentials->hasProvider($provider)) {
            throw PlatformSettingsException::invalid('Kaldırılacak kayıtlı bağlantı bilgisi yok.');
        }

        $display = $this->source->display($provider);
        $last4 = '';
        foreach ($display['secrets'] as $secret) {
            if (\is_string($secret['last4'] ?? null) && '' !== $secret['last4']) {
                $last4 = $secret['last4'];
            }
        }

        $now = UtcInstant::ensure($this->clock->now());
        $this->credentials->deleteProvider($provider);
        $this->source->invalidate();
        $this->audit($actor, $provider, 'removed', $last4, SecurityAuditOutcome::Success);
        $this->mailer->notify($actor, $provider, 'kaldırıldı', $now);
    }

    private function reauthenticate(Uuid $actorId, string $password): User
    {
        $limit = $this->limiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw PlatformSettingsException::rateLimited('Parola denemesi 15 dakikada en fazla 5 kez yapılabilir. Biraz sonra tekrar deneyin.');
        }

        $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::NONE);
        if (!$actor instanceof User || !$this->adminAuthorization->canManagePlatformSettings($actor)) {
            throw PlatformSettingsException::unauthorized();
        }
        if ('' === $password || !$this->passwordHasher->isPasswordValid($actor, $password)) {
            throw PlatformSettingsException::invalid('Parola doğrulanamadı.');
        }

        return $actor;
    }

    /**
     * @param array<string, string> $submitted
     *
     * @return array<string, string>
     */
    private function candidateFields(string $provider, array $submitted): array
    {
        $names = 'bunny' === $provider
            ? ['zone', 'access_key']
            : ['account_id', 'access_key_id', 'secret_access_key', 'bucket'];
        $fields = [];
        foreach ($names as $name) {
            $raw = trim($submitted[$name] ?? '');
            if ($this->isSecret($provider, $name) && '' === $raw) {
                $kept = $this->source->panelSecret($provider, $name);
                if (!\is_string($kept) || '' === $kept) {
                    throw PlatformSettingsException::invalid('Gizli bağlantı bilgisini yaz.');
                }
                $fields[$name] = $kept;
                continue;
            }
            if ('' === $raw) {
                throw PlatformSettingsException::invalid('Bağlantı bilgileri eksik.');
            }
            $fields[$name] = $raw;
        }

        return $fields;
    }

    /**
     * @param array<string, string> $fields
     */
    private function assertCandidateReady(string $provider, array $fields): void
    {
        if ('bunny' === $provider) {
            $configuration = new BunnyStorageConfiguration($fields['zone'], $fields['access_key'], BunnyStorageConfiguration::ENDPOINT);
        } else {
            $configuration = new R2Configuration($fields['account_id'], $fields['access_key_id'], $fields['secret_access_key'], $fields['bucket']);
        }
        if (!$configuration->isReady()) {
            throw PlatformSettingsException::invalid('Bağlantı bilgileri geçersiz.');
        }
    }

    private function isSecret(string $provider, string $field): bool
    {
        if ('bunny' === $provider) {
            return 'access_key' === $field;
        }

        return \in_array($field, ['access_key_id', 'secret_access_key'], true);
    }

    private function isSelectedForNewFiles(string $provider): bool
    {
        return $this->uploadChoice->forDocuments() === $provider
            || $this->uploadChoice->forQuestionImages() === $provider;
    }

    private function requireProvider(string $provider): string
    {
        $provider = strtolower(trim($provider));
        if (!\in_array($provider, ['bunny', 'r2'], true)) {
            throw PlatformSettingsException::invalid('Depolama seçimi geçersiz.');
        }

        return $provider;
    }

    private function audit(User $actor, string $provider, string $action, string $last4, SecurityAuditOutcome $outcome): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::StorageCredentialsChanged,
            actorType: SecurityAuditActorType::User,
            outcome: $outcome,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'storage_credential',
                'provider' => $provider,
                'action' => $action,
                'last4' => $last4,
            ],
        ), true);
    }
}
