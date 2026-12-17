<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

final class StorageConnectionProbeRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return array<string, array{succeeded: bool, tested_at: \DateTimeImmutable}>
     */
    public function all(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT provider, succeeded, tested_at FROM storage_connection_probes');
        $out = [];
        foreach ($rows as $row) {
            $provider = $row['provider'] ?? null;
            $tested = $row['tested_at'] ?? null;
            if (!\is_string($provider) || !\is_string($tested) || '' === $tested) {
                continue;
            }
            $out[$provider] = [
                'succeeded' => (bool) $row['succeeded'],
                'tested_at' => new \DateTimeImmutable($tested, new \DateTimeZone('UTC')),
            ];
        }

        return $out;
    }

    public function succeeded(string $provider): bool
    {
        $value = $this->connection->fetchOne(
            'SELECT succeeded FROM storage_connection_probes WHERE provider = :provider',
            ['provider' => $provider],
        );

        return false !== $value && (bool) $value;
    }

    public function record(string $provider, bool $succeeded, \DateTimeImmutable $testedAt): void
    {
        $exists = $this->connection->fetchOne(
            'SELECT 1 FROM storage_connection_probes WHERE provider = :provider',
            ['provider' => $provider],
        );
        if (false === $exists) {
            $this->connection->insert('storage_connection_probes', [
                'provider' => $provider,
                'succeeded' => $succeeded ? 1 : 0,
                'tested_at' => $testedAt->format('Y-m-d H:i:s'),
            ]);

            return;
        }

        $this->connection->executeStatement(
            'UPDATE storage_connection_probes SET succeeded = :succeeded, tested_at = :tested_at WHERE provider = :provider',
            [
                'provider' => $provider,
                'succeeded' => $succeeded,
                'tested_at' => $testedAt,
            ],
            [
                'succeeded' => Types::BOOLEAN,
                'tested_at' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }
}
