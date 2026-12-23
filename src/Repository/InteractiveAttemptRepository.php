<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\InteractiveAttempt;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<InteractiveAttempt>
 */
class InteractiveAttemptRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InteractiveAttempt::class);
    }

    public function save(InteractiveAttempt $attempt, bool $flush = true): void
    {
        $this->getEntityManager()->persist($attempt);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @return list<InteractiveAttempt>
     */
    public function recentForUser(User $user, int $limit = 8): array
    {
        /** @var list<InteractiveAttempt> $rows */
        $rows = $this->createQueryBuilder('attempt')
            ->addSelect('content')
            ->innerJoin('attempt.content', 'content')
            ->andWhere('attempt.user = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->orderBy('attempt.finishedAt', 'DESC')
            ->addOrderBy('attempt.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function bestScoreForUser(User $user): ?int
    {
        $score = $this->createQueryBuilder('attempt')
            ->select('MAX(attempt.score)')
            ->andWhere('attempt.user = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();

        return null === $score ? null : (int) $score;
    }

    public function countForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('attempt')
            ->select('COUNT(attempt.id)')
            ->andWhere('attempt.user = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
