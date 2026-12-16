<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ContactSupportSettings;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ContactSupportSettings>
 */
class ContactSupportSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ContactSupportSettings::class);
    }

    public function findDefault(): ?ContactSupportSettings
    {
        $settings = $this->createQueryBuilder('s')
            ->andWhere('s.settingsKey = :key')
            ->setParameter('key', ContactSupportSettings::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $settings instanceof ContactSupportSettings ? $settings : null;
    }

    public function findDefaultForUpdate(): ?ContactSupportSettings
    {
        $settings = $this->createQueryBuilder('s')
            ->andWhere('s.settingsKey = :key')
            ->setParameter('key', ContactSupportSettings::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $settings instanceof ContactSupportSettings ? $settings : null;
    }

    /**
     * @param array{support_email: string, description: string, help_page_id: string} $contactConfig
     */
    public function updateWithExpectedVersion(
        ContactSupportSettings $settings,
        array $contactConfig,
        User $actor,
        \DateTimeImmutable $now,
        int $expectedVersion,
    ): bool {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE contact_support_settings
             SET contact_config = :config,
                 updated_by_id = :actor_id,
                 updated_at = :updated_at,
                 version = version + 1
             WHERE id = :id AND version = :expected_version',
            [
                'config' => json_encode($contactConfig, \JSON_THROW_ON_ERROR),
                'actor_id' => $actor->getId()->toBinary(),
                'updated_at' => $now,
                'id' => $settings->getId()->toBinary(),
                'expected_version' => $expectedVersion,
            ],
            [
                'actor_id' => ParameterType::BINARY,
                'updated_at' => Types::DATETIME_IMMUTABLE,
                'id' => ParameterType::BINARY,
                'expected_version' => ParameterType::INTEGER,
            ],
        );

        return 1 === $affected;
    }

    /**
     * @param array{support_email: string, description: string, help_page_id: string} $contactConfig
     */
    public function insertDefault(
        ContactSupportSettings $settings,
        array $contactConfig,
        User $actor,
        \DateTimeImmutable $now,
    ): void {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO contact_support_settings
                (id, settings_key, contact_config, version, updated_by_id, created_at, updated_at)
             VALUES
                (:id, :settings_key, :config, :version, :actor_id, :created_at, :updated_at)',
            [
                'id' => $settings->getId()->toBinary(),
                'settings_key' => ContactSupportSettings::DEFAULT_KEY,
                'config' => json_encode($contactConfig, \JSON_THROW_ON_ERROR),
                'version' => 1,
                'actor_id' => $actor->getId()->toBinary(),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => ParameterType::BINARY,
                'settings_key' => ParameterType::STRING,
                'version' => ParameterType::INTEGER,
                'actor_id' => ParameterType::BINARY,
                'created_at' => Types::DATETIME_IMMUTABLE,
                'updated_at' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }

    public function deleteWithExpectedVersion(ContactSupportSettings $settings, int $expectedVersion): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM contact_support_settings WHERE id = :id AND version = :expected_version',
            [
                'id' => $settings->getId()->toBinary(),
                'expected_version' => $expectedVersion,
            ],
            [
                'id' => ParameterType::BINARY,
                'expected_version' => ParameterType::INTEGER,
            ],
        );

        return 1 === $affected;
    }
}
