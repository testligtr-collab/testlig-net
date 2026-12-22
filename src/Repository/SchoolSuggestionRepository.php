<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SchoolSuggestion;
use App\Entity\User;
use App\Enum\SchoolSuggestionStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SchoolSuggestion>
 */
final class SchoolSuggestionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SchoolSuggestion::class);
    }

    /**
     * @return list<SchoolSuggestion>
     */
    public function findPending(int $limit = 50): array
    {
        /** @var list<SchoolSuggestion> $rows */
        $rows = $this->createQueryBuilder('suggestion')
            ->innerJoin('suggestion.province', 'province')->addSelect('province')
            ->innerJoin('suggestion.district', 'district')->addSelect('district')
            ->leftJoin('suggestion.suggestedBy', 'user')->addSelect('user')
            ->andWhere('suggestion.status = :status')
            ->setParameter('status', SchoolSuggestionStatus::Bekliyor)
            ->orderBy('suggestion.createdAt', 'ASC')
            ->addOrderBy('suggestion.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function countPending(): int
    {
        return (int) $this->createQueryBuilder('suggestion')
            ->select('COUNT(suggestion.id)')
            ->andWhere('suggestion.status = :status')
            ->setParameter('status', SchoolSuggestionStatus::Bekliyor)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<SchoolSuggestion>
     */
    public function findForUser(User $user): array
    {
        /** @var list<SchoolSuggestion> $rows */
        $rows = $this->createQueryBuilder('suggestion')
            ->andWhere('suggestion.suggestedBy = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->orderBy('suggestion.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
