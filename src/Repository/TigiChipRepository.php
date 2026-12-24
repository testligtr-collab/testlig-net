<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TigiChip;
use App\Enum\TigiSection;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TigiChip>
 */
class TigiChipRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TigiChip::class);
    }

    public function findOneBySectionAndLabel(TigiSection $section, string $label): ?TigiChip
    {
        $chip = $this->findOneBy(['section' => $section, 'label' => $label]);

        return $chip instanceof TigiChip ? $chip : null;
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('chip')
            ->select('COUNT(chip.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<TigiChip>
     */
    public function findBySectionOrdered(TigiSection $section): array
    {
        /** @var list<TigiChip> $rows */
        $rows = $this->createQueryBuilder('chip')
            ->andWhere('chip.section = :section')
            ->setParameter('section', $section)
            ->orderBy('chip.position', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function deleteBySection(TigiSection $section): void
    {
        $this->createQueryBuilder('chip')
            ->delete()
            ->andWhere('chip.section = :section')
            ->setParameter('section', $section)
            ->getQuery()
            ->execute();
    }
}
