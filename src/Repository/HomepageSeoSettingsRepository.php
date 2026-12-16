<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\HomepageSeoSettings;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HomepageSeoSettings>
 */
class HomepageSeoSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HomepageSeoSettings::class);
    }

    public function findDefault(): ?HomepageSeoSettings
    {
        $settings = $this->createQueryBuilder('s')
            ->andWhere('s.settingsKey = :key')
            ->setParameter('key', HomepageSeoSettings::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $settings instanceof HomepageSeoSettings ? $settings : null;
    }

    public function findDefaultForUpdate(): ?HomepageSeoSettings
    {
        $settings = $this->createQueryBuilder('s')
            ->andWhere('s.settingsKey = :key')
            ->setParameter('key', HomepageSeoSettings::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $settings instanceof HomepageSeoSettings ? $settings : null;
    }

    /**
     * Atomically updates the persisted homepage SEO record only if the expected optimistic version matches.
     *
     * @param array{title: string, description: string, social_title: string, social_description: string, social_image: string} $seoConfig
     */
    public function updateWithExpectedVersion(
        HomepageSeoSettings $settings,
        array $seoConfig,
        User $actor,
        \DateTimeImmutable $now,
        int $expectedVersion,
    ): bool {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE homepage_seo_settings
             SET seo_config = :config,
                 updated_by_id = :actor_id,
                 updated_at = :updated_at,
                 version = version + 1
             WHERE id = :id AND version = :expected_version',
            [
                'config' => json_encode($seoConfig, \JSON_THROW_ON_ERROR),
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
     * Inserts the initial homepage SEO row atomically; throws UniqueConstraintViolationException
     * if another concurrent transaction inserted first.
     *
     * @param array{title: string, description: string, social_title: string, social_description: string, social_image: string} $seoConfig
     */
    public function insertDefault(
        HomepageSeoSettings $settings,
        array $seoConfig,
        User $actor,
        \DateTimeImmutable $now,
    ): void {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO homepage_seo_settings
                (id, settings_key, seo_config, version, updated_by_id, created_at, updated_at)
             VALUES
                (:id, :settings_key, :config, :version, :actor_id, :created_at, :updated_at)',
            [
                'id' => $settings->getId()->toBinary(),
                'settings_key' => HomepageSeoSettings::DEFAULT_KEY,
                'config' => json_encode($seoConfig, \JSON_THROW_ON_ERROR),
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

    /**
     * Deletes the persisted homepage SEO record (return to the code defaults) only if
     * the expected optimistic version still matches.
     */
    public function deleteWithExpectedVersion(HomepageSeoSettings $settings, int $expectedVersion): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM homepage_seo_settings WHERE id = :id AND version = :expected_version',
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
