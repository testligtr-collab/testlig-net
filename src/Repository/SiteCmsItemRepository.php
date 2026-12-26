<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SiteCmsItem;
use App\Enum\SiteCmsKind;
use App\Enum\SiteCmsStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SiteCmsItem>
 */
final class SiteCmsItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SiteCmsItem::class);
    }

    /**
     * @return list<SiteCmsItem>
     */
    public function listAdmin(SiteCmsKind $kind): array
    {
        /** @var list<SiteCmsItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->andWhere('i.kind = :kind')
            ->setParameter('kind', $kind)
            ->orderBy('i.position', 'ASC')
            ->addOrderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<SiteCmsItem>
     */
    public function listPublished(SiteCmsKind $kind): array
    {
        /** @var list<SiteCmsItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->andWhere('i.kind = :kind')
            ->andWhere('i.status = :status')
            ->setParameter('kind', $kind)
            ->setParameter('status', SiteCmsStatus::Published)
            ->orderBy('i.position', 'ASC')
            ->addOrderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function nextPosition(SiteCmsKind $kind): int
    {
        $max = $this->createQueryBuilder('i')
            ->select('MAX(i.position)')
            ->andWhere('i.kind = :kind')
            ->setParameter('kind', $kind)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $max ? 1 : ((int) $max) + 1;
    }

    public function countKind(SiteCmsKind $kind): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->andWhere('i.kind = :kind')
            ->setParameter('kind', $kind)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
