<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

final class StorageCredentialRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<array{provider: string, field_name: string, encrypted_value: string, last4: ?string, version: int, updated_at: string}>
     */
    public function all(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT provider, field_name, encrypted_value, last4, version, updated_at FROM storage_credential',
        );
        $out = [];
        foreach ($rows as $row) {
            if (!\is_string($row['provider'] ?? null) || !\is_string($row['field_name'] ?? null) || !\is_string($row['encrypted_value'] ?? null)) {
                continue;
            }
            $last4 = $row['last4'] ?? null;
            $updated = $row['updated_at'] ?? null;
            if (!\is_string($updated) || '' === $updated) {
                continue;
            }
            $out[] = [
                'provider' => $row['provider'],
                'field_name' => $row['field_name'],
                'encrypted_value' => $row['encrypted_value'],
                'last4' => \is_string($last4) && '' !== $last4 ? $last4 : null,
                'version' => (int) $row['version'],
                'updated_at' => $updated,
            ];
        }

        return $out;
    }

    public function hasProvider(string $provider): bool
    {
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM storage_credential WHERE provider = :provider LIMIT 1',
            ['provider' => $provider],
        );

        return false !== $found && null !== $found;
    }

    public function nextVersion(string $provider): int
    {
        $current = $this->connection->fetchOne(
            'SELECT MAX(version) FROM storage_credential WHERE provider = :provider',
            ['provider' => $provider],
        );

        return false === $current || null === $current ? 1 : ((int) $current) + 1;
    }

    /**
     * @param list<array{field_name: string, encrypted_value: string, last4: ?string}> $fields
     */
    public function replaceProvider(string $provider, array $fields, int $version, Uuid $actorId, \DateTimeImmutable $updatedAt): void
    {
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement(
                'DELETE FROM storage_credential WHERE provider = :provider',
                ['provider' => $provider],
            );
            foreach ($fields as $field) {
                $this->connection->insert('storage_credential', [
                    'provider' => $provider,
                    'field_name' => $field['field_name'],
                    'encrypted_value' => $field['encrypted_value'],
                    'last4' => $field['last4'],
                    'version' => $version,
                    'updated_by_id' => $actorId->toBinary(),
                    'updated_at' => $updatedAt->format('Y-m-d H:i:s'),
                ], [
                    'updated_by_id' => Types::BINARY,
                ]);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    public function deleteProvider(string $provider): void
    {
        $this->connection->executeStatement(
            'DELETE FROM storage_credential WHERE provider = :provider',
            ['provider' => $provider],
        );
    }
}
