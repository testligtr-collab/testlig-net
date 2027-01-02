<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PlatformSettings;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Raw compare-and-set access for the single platform_settings row.
 *
 * @extends ServiceEntityRepository<PlatformSettings>
 */
class PlatformSettingsRepository extends ServiceEntityRepository
{
    private const COLUMNS = 'id, maintenance_enabled, maintenance_message, banner_enabled, banner_text, banner_tone,
        banner_link_page_id, banner_starts_at, banner_ends_at, feature_flags, upload_storage_provider, image_storage_provider, backup_storage_provider, version, updated_at';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlatformSettings::class);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchRow(): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT '.self::COLUMNS.' FROM platform_settings WHERE settings_key = :key LIMIT 1',
            ['key' => PlatformSettings::DEFAULT_KEY],
        );

        return false === $row ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchRowForUpdate(): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT '.self::COLUMNS.' FROM platform_settings WHERE settings_key = :key LIMIT 1 FOR UPDATE',
            ['key' => PlatformSettings::DEFAULT_KEY],
        );

        return false === $row ? null : $row;
    }

    /**
     * @param array<string, mixed> $values normalized values, see PlatformSettingsManager
     */
    public function insert(array $values, User $actor, \DateTimeImmutable $now): Uuid
    {
        $id = Uuid::v7();
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO platform_settings
                (id, settings_key, maintenance_enabled, maintenance_message, banner_enabled, banner_text, banner_tone,
                 banner_link_page_id, banner_starts_at, banner_ends_at, feature_flags, upload_storage_provider, image_storage_provider, backup_storage_provider, version, updated_by_id, created_at, updated_at)
             VALUES
                (:id, :settings_key, :maintenance_enabled, :maintenance_message, :banner_enabled, :banner_text, :banner_tone,
                 :banner_link_page_id, :banner_starts_at, :banner_ends_at, :feature_flags, :upload_storage_provider, :image_storage_provider, :backup_storage_provider, 1, :actor_id, :now, :now)',
            $this->params($values) + [
                'id' => $id->toBinary(),
                'settings_key' => PlatformSettings::DEFAULT_KEY,
                'actor_id' => $actor->getId()->toBinary(),
                'now' => $now,
            ],
            $this->types() + [
                'id' => ParameterType::BINARY,
                'actor_id' => ParameterType::BINARY,
                'now' => Types::DATETIME_IMMUTABLE,
            ],
        );

        return $id;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updateWithExpectedVersion(Uuid $id, array $values, User $actor, \DateTimeImmutable $now, int $expectedVersion): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE platform_settings
             SET maintenance_enabled = :maintenance_enabled,
                 maintenance_message = :maintenance_message,
                 banner_enabled = :banner_enabled,
                 banner_text = :banner_text,
                 banner_tone = :banner_tone,
                 banner_link_page_id = :banner_link_page_id,
                 banner_starts_at = :banner_starts_at,
                 banner_ends_at = :banner_ends_at,
                 feature_flags = :feature_flags,
                 upload_storage_provider = :upload_storage_provider,
                 image_storage_provider = :image_storage_provider,
                 backup_storage_provider = :backup_storage_provider,
                 updated_by_id = :actor_id,
                 updated_at = :now,
                 version = version + 1
             WHERE id = :id AND version = :expected_version',
            $this->params($values) + [
                'id' => $id->toBinary(),
                'actor_id' => $actor->getId()->toBinary(),
                'now' => $now,
                'expected_version' => $expectedVersion,
            ],
            $this->types() + [
                'id' => ParameterType::BINARY,
                'actor_id' => ParameterType::BINARY,
                'now' => Types::DATETIME_IMMUTABLE,
                'expected_version' => ParameterType::INTEGER,
            ],
        );

        return 1 === $affected;
    }

    public function deleteWithExpectedVersion(Uuid $id, int $expectedVersion): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM platform_settings WHERE id = :id AND version = :expected_version',
            ['id' => $id->toBinary(), 'expected_version' => $expectedVersion],
            ['id' => ParameterType::BINARY, 'expected_version' => ParameterType::INTEGER],
        );

        return 1 === $affected;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function params(array $values): array
    {
        $link = $values['banner_link_page_id'] ?? null;

        return [
            'maintenance_enabled' => $values['maintenance_enabled'],
            'maintenance_message' => $values['maintenance_message'],
            'banner_enabled' => $values['banner_enabled'],
            'banner_text' => $values['banner_text'],
            'banner_tone' => $values['banner_tone'],
            'banner_link_page_id' => \is_string($link) && '' !== $link ? Uuid::fromString($link)->toBinary() : null,
            'banner_starts_at' => $values['banner_starts_at'],
            'banner_ends_at' => $values['banner_ends_at'],
            'feature_flags' => json_encode($values['feature_flags'] ?? [], \JSON_THROW_ON_ERROR),
            'upload_storage_provider' => $values['upload_storage_provider'] ?? null,
            'image_storage_provider' => $values['image_storage_provider'] ?? null,
            'backup_storage_provider' => $values['backup_storage_provider'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function types(): array
    {
        return [
            'maintenance_enabled' => ParameterType::BOOLEAN,
            'maintenance_message' => ParameterType::STRING,
            'banner_enabled' => ParameterType::BOOLEAN,
            'banner_text' => ParameterType::STRING,
            'banner_tone' => ParameterType::STRING,
            'banner_link_page_id' => ParameterType::BINARY,
            'banner_starts_at' => Types::DATETIME_IMMUTABLE,
            'banner_ends_at' => Types::DATETIME_IMMUTABLE,
            'feature_flags' => ParameterType::STRING,
            'upload_storage_provider' => ParameterType::STRING,
            'image_storage_provider' => ParameterType::STRING,
            'backup_storage_provider' => ParameterType::STRING,
        ];
    }
}
