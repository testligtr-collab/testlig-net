<?php

declare(strict_types=1);

namespace App\LearningContent\Document;

use App\Exception\LearningContentException;
use App\Storage\StorageCredentialSource;

/**
 * Bunny Storage settings. Panel values win when they decrypt; otherwise the environment is used.
 * Values are never written to logs.
 */
final class BunnyStorageConfiguration
{
    public const ENDPOINT = 'https://storage.bunnycdn.com';

    public function __construct(
        private readonly string $zone,
        private readonly string $accessKey,
        private readonly string $endpoint,
        private readonly ?StorageCredentialSource $source = null,
    ) {
    }

    public function assertReady(): void
    {
        if (!$this->isReady()) {
            throw LearningContentException::assetInvalid('Bunny yapılandırması eksik.');
        }
    }

    public function isReady(): bool
    {
        [$zone, $accessKey, $endpoint] = $this->values();

        return self::ENDPOINT === $endpoint
            && 1 === preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $zone)
            && '' !== $accessKey
            && !preg_match('/\s/', $accessKey);
    }

    public function zone(): string
    {
        $this->assertReady();

        return $this->values()[0];
    }

    public function accessKey(): string
    {
        $this->assertReady();

        return $this->values()[1];
    }

    public function endpoint(): string
    {
        $this->assertReady();

        return self::ENDPOINT;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function values(): array
    {
        if (!$this->source instanceof StorageCredentialSource) {
            return [$this->zone, $this->accessKey, $this->endpoint];
        }

        $resolved = $this->source->bunny();
        if ($resolved['reentry']) {
            return ['', '', self::ENDPOINT];
        }

        return [$resolved['zone'], $resolved['access_key'], $resolved['endpoint']];
    }
}
