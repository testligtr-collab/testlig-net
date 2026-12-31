<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\LegalConsent;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LegalConsent>
 */
final class LegalConsentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LegalConsent::class);
    }

    /**
     * @return list<string> "document_key|document_version" pairs this user accepted
     */
    public function acceptedPairs(User $user): array
    {
        /** @var list<array{documentKey: string, documentVersion: string}> $rows */
        $rows = $this->createQueryBuilder('c')
            ->select('c.documentKey', 'c.documentVersion')
            ->andWhere('c.user = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): string => $row['documentKey'].'|'.$row['documentVersion'], $rows);
    }

    /**
     * @return list<LegalConsent>
     */
    public function findForUser(User $user): array
    {
        /** @var list<LegalConsent> $rows */
        $rows = $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->orderBy('c.acceptedAt', 'DESC')
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
