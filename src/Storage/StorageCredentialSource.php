<?php

declare(strict_types=1);

namespace App\Storage;

use App\LearningContent\Document\BunnyStorageConfiguration;
use App\Repository\StorageCredentialRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Single reader for Bunny and R2 settings.
 * A decryptable panel record wins. Missing panel records keep the environment values.
 * Cache holds ciphertext only. Secrets are decrypted in memory when configuration is read.
 *
 * @phpstan-type CachedRow array{provider: string, field_name: string, encrypted_value: string, last4: ?string, version: int, updated_at: string}
 * @phpstan-type BunnyValues array{zone: string, access_key: string, endpoint: string, reentry: bool, origin: string}
 * @phpstan-type R2Values array{account_id: string, access_key_id: string, secret_access_key: string, bucket: string, reentry: bool, origin: string}
 */
final class StorageCredentialSource
{
    public const CACHE_KEY = 'storage_credentials.snapshot.v1';
    public const TTL_SECONDS = 30;

    /** @var list<CachedRow>|null */
    private ?array $requestRows = null;

    public function __construct(
        private readonly StorageCredentialRepository $repository,
        private readonly StorageCredentialCipher $cipher,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(BUNNY_STORAGE_ZONE)%')]
        private readonly string $bunnyZone,
        #[Autowire('%env(BUNNY_STORAGE_ACCESS_KEY)%')]
        private readonly string $bunnyAccessKey,
        #[Autowire('%env(BUNNY_STORAGE_ENDPOINT)%')]
        private readonly string $bunnyEndpoint,
        #[Autowire('%env(R2_ACCOUNT_ID)%')]
        private readonly string $r2AccountId,
        #[Autowire('%env(R2_ACCESS_KEY_ID)%')]
        private readonly string $r2AccessKeyId,
        #[Autowire('%env(R2_SECRET_ACCESS_KEY)%')]
        private readonly string $r2SecretAccessKey,
        #[Autowire('%env(R2_BUCKET)%')]
        private readonly string $r2Bucket,
    ) {
    }

    /**
     * @return BunnyValues
     */
    public function bunny(): array
    {
        $panel = $this->panelFields('bunny');
        if (null === $panel) {
            return [
                'zone' => $this->bunnyZone,
                'access_key' => $this->bunnyAccessKey,
                'endpoint' => $this->bunnyEndpoint,
                'reentry' => false,
                'origin' => 'env',
            ];
        }
        if ($panel['reentry']) {
            return [
                'zone' => '',
                'access_key' => '',
                'endpoint' => BunnyStorageConfiguration::ENDPOINT,
                'reentry' => true,
                'origin' => 'panel',
            ];
        }

        return [
            'zone' => $panel['fields']['zone'] ?? '',
            'access_key' => $panel['fields']['access_key'] ?? '',
            'endpoint' => BunnyStorageConfiguration::ENDPOINT,
            'reentry' => false,
            'origin' => 'panel',
        ];
    }

    /**
     * @return R2Values
     */
    public function r2(): array
    {
        $panel = $this->panelFields('r2');
        if (null === $panel) {
            return [
                'account_id' => $this->r2AccountId,
                'access_key_id' => $this->r2AccessKeyId,
                'secret_access_key' => $this->r2SecretAccessKey,
                'bucket' => $this->r2Bucket,
                'reentry' => false,
                'origin' => 'env',
            ];
        }
        if ($panel['reentry']) {
            return [
                'account_id' => '',
                'access_key_id' => '',
                'secret_access_key' => '',
                'bucket' => '',
                'reentry' => true,
                'origin' => 'panel',
            ];
        }

        return [
            'account_id' => $panel['fields']['account_id'] ?? '',
            'access_key_id' => $panel['fields']['access_key_id'] ?? '',
            'secret_access_key' => $panel['fields']['secret_access_key'] ?? '',
            'bucket' => $panel['fields']['bucket'] ?? '',
            'reentry' => false,
            'origin' => 'panel',
        ];
    }

    /**
     * Display data. Secret plaintext is never included.
     *
     * @return array{origin: string, reentry: bool, zone: string, account_id: string, bucket: string, secrets: array<string, array{saved: bool, last4: ?string, updated_at: ?string}>}
     */
    public function display(string $provider): array
    {
        $rows = $this->rowsFor($provider);
        if ([] === $rows) {
            $bunny = 'bunny' === $provider ? $this->bunny() : null;
            $r2 = 'r2' === $provider ? $this->r2() : null;

            return [
                'origin' => 'env',
                'reentry' => false,
                'zone' => $bunny['zone'] ?? '',
                'account_id' => $r2['account_id'] ?? '',
                'bucket' => $r2['bucket'] ?? '',
                'secrets' => [],
            ];
        }

        $secrets = [];
        $zone = '';
        $accountId = '';
        $bucket = '';
        $reentry = false;
        foreach ($rows as $row) {
            $plain = $this->cipher->decrypt($row['encrypted_value']);
            if (null === $plain) {
                $reentry = true;
                continue;
            }
            if ('zone' === $row['field_name']) {
                $zone = $plain;
            } elseif ('account_id' === $row['field_name']) {
                $accountId = $plain;
            } elseif ('bucket' === $row['field_name']) {
                $bucket = $plain;
            } else {
                $secrets[$row['field_name']] = [
                    'saved' => true,
                    'last4' => $row['last4'],
                    'updated_at' => $row['updated_at'],
                ];
            }
        }

        return [
            'origin' => 'panel',
            'reentry' => $reentry,
            'zone' => $reentry ? '' : $zone,
            'account_id' => $reentry ? '' : $accountId,
            'bucket' => $reentry ? '' : $bucket,
            'secrets' => $reentry ? [] : $secrets,
        ];
    }

    /**
     * @return array{site_key: string, secret_key: string, reentry: bool, saved: bool}
     */
    public function turnstile(): array
    {
        $panel = $this->panelFields('turnstile');
        if (null === $panel) {
            return ['site_key' => '', 'secret_key' => '', 'reentry' => false, 'saved' => false];
        }
        if ($panel['reentry']) {
            return ['site_key' => '', 'secret_key' => '', 'reentry' => true, 'saved' => true];
        }

        return [
            'site_key' => $panel['fields']['site_key'] ?? '',
            'secret_key' => $panel['fields']['secret_key'] ?? '',
            'reentry' => false,
            'saved' => true,
        ];
    }

    public function panelSecret(string $provider, string $field): ?string
    {
        foreach ($this->rowsFor($provider) as $row) {
            if ($row['field_name'] !== $field) {
                continue;
            }

            return $this->cipher->decrypt($row['encrypted_value']);
        }

        return null;
    }

    public function invalidate(): void
    {
        $this->requestRows = null;
        try {
            $this->cache->delete(self::CACHE_KEY);
        } catch (\Throwable $e) {
            $this->logger->error('Storage credential cache could not be cleared.', ['exception' => $e]);
        }
    }

    /**
     * @return array{reentry: bool, fields: array<string, string>}|null
     */
    private function panelFields(string $provider): ?array
    {
        $rows = $this->rowsFor($provider);
        if ([] === $rows) {
            return null;
        }

        $fields = [];
        foreach ($rows as $row) {
            $plain = $this->cipher->decrypt($row['encrypted_value']);
            if (null === $plain) {
                return ['reentry' => true, 'fields' => []];
            }
            $fields[$row['field_name']] = $plain;
        }

        return ['reentry' => false, 'fields' => $fields];
    }

    /**
     * @return list<CachedRow>
     */
    private function rowsFor(string $provider): array
    {
        $matched = [];
        foreach ($this->rows() as $row) {
            if ($row['provider'] === $provider) {
                $matched[] = $row;
            }
        }

        return $matched;
    }

    /**
     * @return list<CachedRow>
     */
    private function rows(): array
    {
        if (null !== $this->requestRows) {
            return $this->requestRows;
        }

        try {
            /** @var list<CachedRow> $rows */
            $rows = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
                $item->expiresAfter(self::TTL_SECONDS);

                return $this->repository->all();
            });
        } catch (\Throwable $e) {
            $this->logger->error('Storage credentials could not be read.', ['exception' => $e]);
            $rows = $this->repository->all();
        }

        $this->requestRows = $rows;

        return $rows;
    }
}
