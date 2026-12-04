<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MenuFooterLayout;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MenuFooterLayout>
 */
class MenuFooterLayoutRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MenuFooterLayout::class);
    }

    public function findDefault(): ?MenuFooterLayout
    {
        $layout = $this->createQueryBuilder('m')
            ->andWhere('m.layoutKey = :key')
            ->setParameter('key', MenuFooterLayout::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $layout instanceof MenuFooterLayout ? $layout : null;
    }

    public function findDefaultForUpdate(): ?MenuFooterLayout
    {
        $layout = $this->createQueryBuilder('m')
            ->andWhere('m.layoutKey = :key')
            ->setParameter('key', MenuFooterLayout::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $layout instanceof MenuFooterLayout ? $layout : null;
    }

    /**
     * Atomically updates the persisted default layout only when expected optimistic version matches.
     *
     * @param array<string, list<array{key: string, visible: bool}>|string> $layoutConfig
     */
    public function updateWithExpectedVersion(
        MenuFooterLayout $layout,
        array $layoutConfig,
        User $actor,
        \DateTimeImmutable $now,
        int $expectedVersion,
    ): bool {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE menu_footer_layouts
             SET layout_config = :config,
                 updated_by_id = :actor_id,
                 updated_at = :updated_at,
                 version = version + 1
             WHERE id = :id AND version = :expected_version',
            [
                'config' => json_encode($layoutConfig, \JSON_THROW_ON_ERROR),
                'actor_id' => $actor->getId()->toBinary(),
                'updated_at' => $now,
                'id' => $layout->getId()->toBinary(),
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
     * Inserts the initial default layout row atomically; throws UniqueConstraintViolationException
     * if another concurrent transaction inserted first.
     *
     * @param array<string, list<array{key: string, visible: bool}>|string> $layoutConfig
     */
    public function insertDefault(
        MenuFooterLayout $layout,
        array $layoutConfig,
        User $actor,
        \DateTimeImmutable $now,
    ): void {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO menu_footer_layouts
                (id, layout_key, layout_config, version, updated_by_id, created_at, updated_at)
             VALUES
                (:id, :layout_key, :config, :version, :actor_id, :created_at, :updated_at)',
            [
                'id' => $layout->getId()->toBinary(),
                'layout_key' => MenuFooterLayout::DEFAULT_KEY,
                'config' => json_encode($layoutConfig, \JSON_THROW_ON_ERROR),
                'version' => 1,
                'actor_id' => $actor->getId()->toBinary(),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => ParameterType::BINARY,
                'layout_key' => ParameterType::STRING,
                'version' => ParameterType::INTEGER,
                'actor_id' => ParameterType::BINARY,
                'created_at' => Types::DATETIME_IMMUTABLE,
                'updated_at' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }
}
