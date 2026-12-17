<?php

declare(strict_types=1);

namespace App\LearningContent\Document;

use App\Exception\LearningContentException;
use App\Storage\StorageCredentialSource;

/**
 * R2 settings. Panel values win when they decrypt; otherwise the environment is used.
 * Values are never written to logs.
 */
final class R2Configuration
{
    public function __construct(
        private readonly string $accountId,
        private readonly string $accessKeyId,
        private readonly string $secretAccessKey,
        private readonly string $bucket,
        private readonly ?StorageCredentialSource $source = null,
    ) {
    }

    public function assertReady(): void
    {
        if (!$this->isReady()) {
            throw LearningContentException::assetInvalid('R2 yapılandırması eksik.');
        }
    }

    public function isReady(): bool
    {
        [$accountId, $accessKeyId, $secretAccessKey, $bucket] = $this->values();

        return 1 === preg_match('/^[a-f0-9]{32}$/', $accountId)
            && '' !== $accessKeyId
            && !str_contains($accessKeyId, ' ')
            && '' !== $secretAccessKey
            && 1 === preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket);
    }

    public function euEndpoint(): string
    {
        $this->assertReady();

        return 'https://'.$this->values()[0].'.eu.r2.cloudflarestorage.com';
    }

    public function bucket(): string
    {
        $this->assertReady();

        return $this->values()[3];
    }

    public function accountId(): string
    {
        $this->assertReady();

        return $this->values()[0];
    }

    public function accessKeyId(): string
    {
        $this->assertReady();

        return $this->values()[1];
    }

    public function secretAccessKey(): string
    {
        $this->assertReady();

        return $this->values()[2];
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function values(): array
    {
        if (!$this->source instanceof StorageCredentialSource) {
            return [$this->accountId, $this->accessKeyId, $this->secretAccessKey, $this->bucket];
        }

        $resolved = $this->source->r2();
        if ($resolved['reentry']) {
            return ['', '', '', ''];
        }

        return [$resolved['account_id'], $resolved['access_key_id'], $resolved['secret_access_key'], $resolved['bucket']];
    }
}
