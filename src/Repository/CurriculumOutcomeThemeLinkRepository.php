<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CurriculumOutcomeThemeLink;
use App\Entity\CurriculumProgram;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CurriculumOutcomeThemeLink>
 */
class CurriculumOutcomeThemeLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CurriculumOutcomeThemeLink::class);
    }

    public function countForProgram(CurriculumProgram $program): int
    {
        return (int) $this->createQueryBuilder('link')
            ->select('COUNT(link.id)')
            ->andWhere('link.curriculumProgram = :program')
            ->setParameter('program', $program->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<CurriculumOutcomeThemeLink>
     */
    public function findForProgramOrdered(CurriculumProgram $program): array
    {
        /** @var list<CurriculumOutcomeThemeLink> $rows */
        $rows = $this->createQueryBuilder('link')
            ->addSelect('unit', 'outcome')
            ->innerJoin('link.unit', 'unit')
            ->innerJoin('link.outcome', 'outcome')
            ->andWhere('link.curriculumProgram = :program')
            ->setParameter('program', $program->getId(), 'uuid')
            ->orderBy('unit.position', 'ASC')
            ->addOrderBy('link.position', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
