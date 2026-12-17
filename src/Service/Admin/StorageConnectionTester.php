<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\SecurityAuditContext;
use App\Entity\User;
use App\Enum\LearningDocumentStorageProvider;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\PlatformSettingsException;
use App\LearningContent\Document\BunnyLearningDocumentStorage;
use App\LearningContent\Document\BunnyStorageClient;
use App\LearningContent\Document\BunnyStorageConfiguration;
use App\LearningContent\Document\CloudflareR2ObjectClient;
use App\LearningContent\Document\LearningDocumentByteStore;
use App\LearningContent\Document\LearningDocumentStorage;
use App\LearningContent\Document\R2Configuration;
use App\LearningContent\Document\R2LearningDocumentStorage;
use App\Repository\StorageConnectionProbeRepository;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\LockMode;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * SuperAdmin connection probe: write, read back, then delete a temporary object.
 * Secrets are never returned.
 */
final class StorageConnectionTester
{
    public function __construct(
        private readonly FreshUserLoader $freshUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly LearningDocumentStorage $local,
        private readonly BunnyLearningDocumentStorage $bunny,
        private readonly R2LearningDocumentStorage $r2,
        private readonly BunnyStorageConfiguration $bunnyConfiguration,
        private readonly R2Configuration $r2Configuration,
        private readonly StorageConnectionProbeRepository $probes,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%kernel.project_dir%/var/learning-document-private')]
        private readonly string $probeDirectory,
        #[Autowire(service: 'limiter.admin_storage_connection_test')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    public function test(Uuid $actorId, string $provider): bool
    {
        $provider = strtolower(trim($provider));
        if (!\in_array($provider, ['local', 'bunny', 'r2'], true)) {
            throw PlatformSettingsException::invalid('Depolama seçimi geçersiz.');
        }

        $limit = $this->limiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw PlatformSettingsException::rateLimited();
        }

        $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::NONE);
        if (!$freshActor instanceof User || !$this->adminAuthorization->canManagePlatformSettings($freshActor)) {
            throw PlatformSettingsException::unauthorized();
        }

        $ok = $this->probe($provider);
        $now = UtcInstant::ensure($this->clock->now());
        $this->probes->record($provider, $ok, $now);
        $this->auditRecorder->record(new SecurityAuditContext(
            action: SecurityAuditAction::StorageConnectionTested,
            actorType: SecurityAuditActorType::User,
            outcome: $ok ? SecurityAuditOutcome::Success : SecurityAuditOutcome::Failure,
            actorUser: $freshActor,
            metadata: [
                'resource_type' => 'platform_settings',
                'provider' => $provider,
            ],
        ), true);

        return $ok;
    }

    /**
     * Write, read back, and delete using candidate values that are not saved yet.
     *
     * @param array<string, string> $fields
     */
    public function probeCandidate(string $provider, array $fields): bool
    {
        try {
            $store = $this->candidateStore($provider, $fields);
        } catch (\Throwable) {
            return false;
        }

        return $this->probeStore($store);
    }

    public function isConfigured(string $provider): bool
    {
        return match ($provider) {
            LearningDocumentStorageProvider::Local->value => true,
            LearningDocumentStorageProvider::Bunny->value => $this->bunnyConfiguration->isReady(),
            LearningDocumentStorageProvider::R2->value => $this->r2Configuration->isReady(),
            default => false,
        };
    }

    private function probe(string $provider): bool
    {
        if (!$this->isConfigured($provider)) {
            return false;
        }

        return $this->probeStore($this->store($provider));
    }

    private function probeStore(LearningDocumentByteStore $store): bool
    {
        $bytes = 'testlig-storage-probe-'.bin2hex(random_bytes(8));
        $sha = hash('sha256', $bytes);
        $key = null;
        try {
            $key = $store->write($bytes);
            $read = $store->read($key, $sha);

            return hash_equals($bytes, $read);
        } catch (\Throwable) {
            return false;
        } finally {
            if (\is_string($key)) {
                $store->deleteQuietly($key);
            }
        }
    }

    /**
     * @param array<string, string> $fields
     */
    private function candidateStore(string $provider, array $fields): LearningDocumentByteStore
    {
        if ('bunny' === $provider) {
            $configuration = new BunnyStorageConfiguration(
                $fields['zone'] ?? '',
                $fields['access_key'] ?? '',
                BunnyStorageConfiguration::ENDPOINT,
            );

            return new BunnyLearningDocumentStorage(
                new BunnyStorageClient($this->httpClient, $configuration),
                $this->probeDirectory,
            );
        }

        $configuration = new R2Configuration(
            $fields['account_id'] ?? '',
            $fields['access_key_id'] ?? '',
            $fields['secret_access_key'] ?? '',
            $fields['bucket'] ?? '',
        );

        return new R2LearningDocumentStorage(
            new CloudflareR2ObjectClient($configuration),
            $this->probeDirectory,
        );
    }

    private function store(string $provider): LearningDocumentByteStore
    {
        return match ($provider) {
            'bunny' => $this->bunny,
            'r2' => $this->r2,
            default => $this->local,
        };
    }
}
