<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\HeroSlideLayout;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HeroSlideLayout>
 */
class HeroSlideLayoutRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HeroSlideLayout::class);
    }

    public function findDefault(): ?HeroSlideLayout
    {
        $layout = $this->createQueryBuilder('h')
            ->andWhere('h.layoutKey = :key')
            ->setParameter('key', HeroSlideLayout::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $layout instanceof HeroSlideLayout ? $layout : null;
    }

    public function findDefaultForUpdate(): ?HeroSlideLayout
    {
        $layout = $this->createQueryBuilder('h')
            ->andWhere('h.layoutKey = :key')
            ->setParameter('key', HeroSlideLayout::DEFAULT_KEY)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $layout instanceof HeroSlideLayout ? $layout : null;
    }

    /**
     * Atomically updates the persisted default layout only if the expected optimistic version matches.
     *
     * @param list<array{title: string, lead: string, image: string, button_target: string|null, button_label: string|null}> $slidesConfig
     */
    public function updateWithExpectedVersion(
        HeroSlideLayout $layout,
        array $slidesConfig,
        User $actor,
        \DateTimeImmutable $now,
        int $expectedVersion,
    ): bool {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE hero_slide_layouts
             SET slides_config = :config,
                 updated_by_id = :actor_id,
                 updated_at = :updated_at,
                 version = version + 1
             WHERE id = :id AND version = :expected_version',
            [
                'config' => json_encode($slidesConfig, \JSON_THROW_ON_ERROR),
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
     * @param list<array{title: string, lead: string, image: string, button_target: string|null, button_label: string|null}> $slidesConfig
     */
    public function insertDefault(
        HeroSlideLayout $layout,
        array $slidesConfig,
        User $actor,
        \DateTimeImmutable $now,
    ): void {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO hero_slide_layouts
                (id, layout_key, slides_config, version, updated_by_id, created_at, updated_at)
             VALUES
                (:id, :layout_key, :config, :version, :actor_id, :created_at, :updated_at)',
            [
                'id' => $layout->getId()->toBinary(),
                'layout_key' => HeroSlideLayout::DEFAULT_KEY,
                'config' => json_encode($slidesConfig, \JSON_THROW_ON_ERROR),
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

    /**
     * Deletes the persisted default layout (return to the code-defined hero) only if
     * the expected optimistic version still matches.
     */
    public function deleteWithExpectedVersion(HeroSlideLayout $layout, int $expectedVersion): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM hero_slide_layouts WHERE id = :id AND version = :expected_version',
            [
                'id' => $layout->getId()->toBinary(),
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
