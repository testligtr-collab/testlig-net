<?php

declare(strict_types=1);

namespace App\Backup;

use App\LearningContent\Document\BunnyStorageConfiguration;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Keeps database backups in the private Bunny storage zone under "yedekler/".
 * One file per day (db-YYYY-MM-DD.sql.gz); older days are removed after the retention window.
 */
class BunnyBackupStore
{
    public const FOLDER = 'yedekler';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly BunnyStorageConfiguration $configuration,
    ) {
    }

    public function isReady(): bool
    {
        return $this->configuration->isReady();
    }

    public static function nameFor(\DateTimeImmutable $day): string
    {
        return 'db-'.$day->format('Y-m-d').'.sql.gz';
    }

    /**
     * @throws \RuntimeException
     */
    public function upload(string $path, string $name): void
    {
        $handle = fopen($path, 'r');
        if (false === $handle) {
            throw new \RuntimeException('Yedek dosyası okunamadı.');
        }
        try {
            $response = $this->httpClient->request('PUT', $this->url($name), [
                'headers' => [
                    'AccessKey' => $this->configuration->accessKey(),
                    'Content-Type' => 'application/gzip',
                    'Checksum' => strtoupper((string) hash_file('sha256', $path)),
                ],
                'body' => $handle,
                'max_redirects' => 0,
                'timeout' => 600,
            ]);
            if (201 !== $response->getStatusCode()) {
                throw new \RuntimeException('Yedek Bunny\'ye yüklenemedi (HTTP '.$response->getStatusCode().').');
            }
        } finally {
            if (\is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * Deletes the backups of the given days; missing files are fine.
     *
     * @param list<\DateTimeImmutable> $days
     */
    public function deleteDays(array $days): int
    {
        $deleted = 0;
        foreach ($days as $day) {
            try {
                $response = $this->httpClient->request('DELETE', $this->url(self::nameFor($day)), [
                    'headers' => ['AccessKey' => $this->configuration->accessKey()],
                    'max_redirects' => 0,
                ]);
                if (200 === $response->getStatusCode()) {
                    ++$deleted;
                }
            } catch (\Throwable) {
            }
        }

        return $deleted;
    }

    private function url(string $name): string
    {
        if (1 !== preg_match('/^db-\d{4}-\d{2}-\d{2}\.sql\.gz$/', $name)) {
            throw new \InvalidArgumentException('Invalid backup name.');
        }

        return BunnyStorageConfiguration::ENDPOINT.'/'.rawurlencode($this->configuration->zone()).'/'.self::FOLDER.'/'.$name;
    }
}
