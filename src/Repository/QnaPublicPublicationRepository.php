<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QnaPublicPublication;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<QnaPublicPublication>
 */
class QnaPublicPublicationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QnaPublicPublication::class);
    }

    public function findFreshById(Uuid $id): ?QnaPublicPublication
    {
        $pub = $this->createQueryBuilder('p')
            ->andWhere('p.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $pub instanceof QnaPublicPublication ? $pub : null;
    }

    public function findOneByQuestionId(Uuid $questionId): ?QnaPublicPublication
    {
        $pub = $this->createQueryBuilder('p')
            ->andWhere('IDENTITY(p.question) = :qid')
            ->setParameter('qid', $questionId, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $pub instanceof QnaPublicPublication ? $pub : null;
    }

    public function findOneBySlug(string $slug): ?QnaPublicPublication
    {
        $pub = $this->createQueryBuilder('p')
            ->innerJoin('p.question', 'q')->addSelect('q')
            ->andWhere('p.slug = :slug')
            ->setParameter('slug', $slug)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $pub instanceof QnaPublicPublication ? $pub : null;
    }

    public function slugExists(string $slug): bool
    {
        $id = $this->createQueryBuilder('p')
            ->select('p.id')
            ->andWhere('p.slug = :slug')
            ->setParameter('slug', $slug)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $id;
    }
}
