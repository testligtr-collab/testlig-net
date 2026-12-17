<?php

declare(strict_types=1);

namespace App\Turnstile;

use App\Dto\SecurityAuditContext;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\PlatformSettingsException;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Repository\StorageConnectionProbeRepository;
use App\Repository\StorageCredentialRepository;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Storage\StorageCredentialCipher;
use App\Storage\StorageCredentialMailer;
use App\Storage\StorageCredentialSource;
use App\Time\UtcInstant;
use Doctrine\DBAL\LockMode;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * Saves Turnstile keys with the same encrypted store used for storage credentials.
 */
final class TurnstileCredentialManager
{
    public const PROVIDER = 'turnstile';

    public function __construct(
        private readonly FreshUserLoader $freshUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly StorageCredentialRepository $credentials,
        private readonly StorageCredentialCipher $cipher,
        private readonly StorageCredentialSource $source,
        private readonly StorageConnectionProbeRepository $probes,
        private readonly TurnstileVerifier $verifier,
        private readonly FeatureFlags $flags,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly StorageCredentialMailer $mailer,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.admin_storage_credential_reauth')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    public function save(Uuid $actorId, string $siteKey, string $secretKey, string $password): void
    {
        $actor = $this->reauthenticate($actorId, $password);
        $siteKey = trim($siteKey);
        $secretKey = trim($secretKey);
        if ('' === $secretKey) {
            $kept = $this->source->panelSecret(self::PROVIDER, 'secret_key');
            $secretKey = \is_string($kept) ? $kept : '';
        }
        if ('' === $siteKey || '' === $secretKey) {
            throw PlatformSettingsException::invalid('Site anahtarı ve gizli anahtar gerekli.');
        }
        if (!$this->verifier->secretLooksValid($secretKey)) {
            throw PlatformSettingsException::invalid('Bağlantı kurulamadı, bilgileri kontrol et');
        }

        $now = UtcInstant::ensure($this->clock->now());
        $version = $this->credentials->nextVersion(self::PROVIDER);
        $this->credentials->replaceProvider(self::PROVIDER, [
            [
                'field_name' => 'site_key',
                'encrypted_value' => $this->cipher->encrypt($siteKey),
                'last4' => null,
            ],
            [
                'field_name' => 'secret_key',
                'encrypted_value' => $this->cipher->encrypt($secretKey),
                'last4' => $this->cipher->last4($secretKey),
            ],
        ], $version, $actor->getId(), $now);
        $this->source->invalidate();
        $this->probes->record(self::PROVIDER, true, $now);
        $this->audit($actor, 'saved', $this->cipher->last4($secretKey));
        $this->mailer->notify($actor, 'turnstile', 'kaydedildi', $now);
    }

    public function test(Uuid $actorId): void
    {
        $this->requireManager($actorId);
        $keys = $this->source->turnstile();
        if (!$keys['saved'] || $keys['reentry'] || '' === $keys['secret_key']) {
            throw PlatformSettingsException::invalid('Önce robot doğrulaması anahtarlarını kaydet.');
        }
        $ok = $this->verifier->secretLooksValid($keys['secret_key']);
        $this->probes->record(self::PROVIDER, $ok, UtcInstant::ensure($this->clock->now()));
        if (!$ok) {
            throw PlatformSettingsException::invalid('Bağlantı kurulamadı, bilgileri kontrol et');
        }
    }

    public function remove(Uuid $actorId, string $password, bool $confirmed): void
    {
        $actor = $this->reauthenticate($actorId, $password);
        if (!$confirmed) {
            throw PlatformSettingsException::invalid('Anahtarları kaldırmak için onayı işaretle.');
        }
        if ($this->flags->isEnabled(FeatureFlag::BotProtection)) {
            throw PlatformSettingsException::invalid('Önce robot doğrulamasını kapat.');
        }
        if (!$this->credentials->hasProvider(self::PROVIDER)) {
            throw PlatformSettingsException::invalid('Kaldırılacak kayıtlı anahtar yok.');
        }
        $last4 = '';
        $display = $this->source->display(self::PROVIDER);
        $secret = $display['secrets']['secret_key']['last4'] ?? null;
        if (\is_string($secret)) {
            $last4 = $secret;
        }
        $now = UtcInstant::ensure($this->clock->now());
        $this->credentials->deleteProvider(self::PROVIDER);
        $this->source->invalidate();
        $this->probes->record(self::PROVIDER, false, $now);
        $this->audit($actor, 'removed', $last4);
        $this->mailer->notify($actor, 'turnstile', 'kaldırıldı', $now);
    }

    private function reauthenticate(Uuid $actorId, string $password): User
    {
        $limit = $this->limiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw PlatformSettingsException::rateLimited('Parola denemesi 15 dakikada en fazla 5 kez yapılabilir. Biraz sonra tekrar deneyin.');
        }
        $actor = $this->requireManager($actorId);
        if ('' === $password || !$this->passwordHasher->isPasswordValid($actor, $password)) {
            throw PlatformSettingsException::invalid('Parola doğrulanamadı.');
        }

        return $actor;
    }

    private function requireManager(Uuid $actorId): User
    {
        $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::NONE);
        if (!$actor instanceof User || !$this->adminAuthorization->canManagePlatformSettings($actor)) {
            throw PlatformSettingsException::unauthorized();
        }

        return $actor;
    }

    private function audit(User $actor, string $action, string $last4): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::TurnstileCredentialsChanged,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'storage_credential',
                'provider' => self::PROVIDER,
                'action' => $action,
                'last4' => $last4,
            ],
        ), true);
    }
}
