<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\HomepageSectionLayout;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HomepageSectionLayout>
 */
class HomepageSectionLayoutRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HomepageSectionLayout::class);
    }

    public function findDefault(): ?HomepageSectionLayout
    {
        $layout = $this->createQueryBuilder('h')
            ->andWhere('h.layoutKey = :key')
            ->setParameter('key', HomepageSectionLayout::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $layout instanceof HomepageSectionLayout ? $layout : null;
    }

    public function findDefaultForUpdate(): ?HomepageSectionLayout
    {
        $layout = $this->createQueryBuilder('h')
            ->andWhere('h.layoutKey = :key')
            ->setParameter('key', HomepageSectionLayout::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $layout instanceof HomepageSectionLayout ? $layout : null;
    }

    /**
     * Atomically updates the persisted default layout only if the expected optimistic version matches.
     *
     * @param list<array{key: string, visible: bool}> $sectionsConfig
     */
    public function updateWithExpectedVersion(
        HomepageSectionLayout $layout,
        array $sectionsConfig,
        User $actor,
        \DateTimeImmutable $now,
        int $expectedVersion,
    ): bool {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE homepage_section_layouts
             SET sections_config = :config,
                 updated_by_id = :actor_id,
                 updated_at = :updated_at,
                 version = version + 1
             WHERE id = :id AND version = :expected_version',
            [
                'config' => json_encode($sectionsConfig, \JSON_THROW_ON_ERROR),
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
}
