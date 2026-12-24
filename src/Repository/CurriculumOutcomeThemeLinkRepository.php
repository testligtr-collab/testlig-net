<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CurriculumOutcomeThemeLink;
use App\Entity\CurriculumProgram;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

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
     * @param list<CurriculumProgram> $programs
     *
     * @return array<string, int>
     */
    public function countByPrograms(array $programs): array
    {
        if ([] === $programs) {
            return [];
        }

        $ids = [];
        foreach ($programs as $program) {
            $ids[] = $program->getId()->toBinary();
        }
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT curriculum_program_id AS program_id, COUNT(*) AS total FROM curriculum_outcome_theme_links WHERE curriculum_program_id IN ('.$placeholders.') GROUP BY curriculum_program_id',
            $ids,
        );
        $counts = [];
        foreach ($rows as $row) {
            $raw = $row['program_id'];
            if (!\is_string($raw)) {
                continue;
            }
            $counts[Uuid::fromBinary($raw)->toRfc4122()] = (int) $row['total'];
        }

        return $counts;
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
