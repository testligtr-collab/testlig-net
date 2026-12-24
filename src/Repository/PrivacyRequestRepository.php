<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PrivacyRequest;
use App\Entity\User;
use App\Enum\PrivacyRequestStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PrivacyRequest>
 */
class PrivacyRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PrivacyRequest::class);
    }

    public function latestFor(User $user): ?PrivacyRequest
    {
        /** @var PrivacyRequest|null $row */
        $row = $this->createQueryBuilder('r')
            ->andWhere('r.user = :u')->setParameter('u', $user->getId(), 'uuid')
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row;
    }

    /**
     * @return list<PrivacyRequest>
     */
    public function recent(int $limit = 100): array
    {
        /** @var list<PrivacyRequest> $rows */
        $rows = $this->createQueryBuilder('r')
            ->addSelect('u')
            ->innerJoin('r.user', 'u')
            ->orderBy('r.status', 'DESC')
            ->addOrderBy('r.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
        usort($rows, static fn (PrivacyRequest $a, PrivacyRequest $b): int => [PrivacyRequestStatus::Open !== $a->getStatus(), -$a->getCreatedAt()->getTimestamp()] <=> [PrivacyRequestStatus::Open !== $b->getStatus(), -$b->getCreatedAt()->getTimestamp()]);

        return $rows;
    }
}
