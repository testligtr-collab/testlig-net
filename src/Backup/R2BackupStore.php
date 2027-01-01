<?php

declare(strict_types=1);

namespace App\Backup;

use App\LearningContent\Document\R2Configuration;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;

/**
 * Database backups in the private Cloudflare R2 bucket under "yedekler/" (Hüseyin, 31.12.2026:
 * "site yedeği depolama alanına gitsin", R2 önerildi). Uploads and downloads stream the file, so
 * a large dump never sits in memory.
 */
class R2BackupStore implements OffsiteBackupStore
{
    public const FOLDER = 'yedekler';

    private ?S3Client $client = null;

    public function __construct(
        private readonly R2Configuration $configuration,
        private readonly ?\Closure $httpHandler = null,
    ) {
    }

    public function label(): string
    {
        return 'r2';
    }

    public function isReady(): bool
    {
        return $this->configuration->isReady();
    }

    public function upload(string $path, string $name): void
    {
        $handle = fopen($path, 'r');
        if (false === $handle) {
            throw new \RuntimeException('Yedek dosyası okunamadı.');
        }
        try {
            $this->sdk()->putObject([
                'Bucket' => $this->configuration->bucket(),
                'Key' => $this->key($name),
                'Body' => $handle,
                'ContentType' => 'application/gzip',
                'ChecksumAlgorithm' => 'SHA256',
            ]);
        } catch (\Throwable) {
            throw new \RuntimeException('Yedek R2\'ye yüklenemedi.');
        } finally {
            if (\is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public function download(string $name, string $path): bool
    {
        try {
            $this->sdk()->getObject([
                'Bucket' => $this->configuration->bucket(),
                'Key' => $this->key($name),
                'SaveAs' => $path,
            ]);

            return true;
        } catch (AwsException $exception) {
            if (404 === $exception->getStatusCode() || 'NoSuchKey' === $exception->getAwsErrorCode()) {
                @unlink($path);

                return false;
            }
            throw new \RuntimeException('Yedek R2\'den indirilemedi.');
        } catch (\Throwable) {
            throw new \RuntimeException('Yedek R2\'den indirilemedi.');
        }
    }

    public function deleteDays(array $days): int
    {
        $deleted = 0;
        foreach ($days as $day) {
            try {
                $key = $this->key(BunnyBackupStore::nameFor($day));
                if (!$this->sdk()->doesObjectExistV2($this->configuration->bucket(), $key)) {
                    continue;
                }
                $this->sdk()->deleteObject(['Bucket' => $this->configuration->bucket(), 'Key' => $key]);
                ++$deleted;
            } catch (\Throwable) {
            }
        }

        return $deleted;
    }

    private function key(string $name): string
    {
        if (1 !== preg_match('/^db-\d{4}-\d{2}-\d{2}\.sql\.gz$/', $name)) {
            throw new \InvalidArgumentException('Invalid backup name.');
        }

        return self::FOLDER.'/'.$name;
    }

    private function sdk(): S3Client
    {
        if ($this->client instanceof S3Client) {
            return $this->client;
        }
        $options = [
            'version' => 'latest',
            'region' => 'auto',
            'endpoint' => $this->configuration->euEndpoint(),
            'use_path_style_endpoint' => true,
            'credentials' => [
                'key' => $this->configuration->accessKeyId(),
                'secret' => $this->configuration->secretAccessKey(),
            ],
        ];
        if ($this->httpHandler instanceof \Closure) {
            $options['http_handler'] = $this->httpHandler;
        }

        return $this->client = new S3Client($options);
    }
}
