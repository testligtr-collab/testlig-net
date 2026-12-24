<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CurriculumLearningOutcome;
use App\Entity\CurriculumProgram;
use App\Entity\CurriculumTopic;
use App\Entity\Subject;
use App\Enum\CurriculumContentStatus;
use App\Enum\CurriculumStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<CurriculumLearningOutcome>
 */
class CurriculumLearningOutcomeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CurriculumLearningOutcome::class);
    }

    public function findOneById(Uuid $id): ?CurriculumLearningOutcome
    {
        return $this->find($id);
    }

    public function existsWithCode(CurriculumProgram $program, string $code): bool
    {
        return null !== $this->findOneByProgramAndCode($program, $code);
    }

    public function findOneByProgramAndCode(CurriculumProgram $program, string $code): ?CurriculumLearningOutcome
    {
        /** @var CurriculumLearningOutcome|null $outcome */
        $outcome = $this->createQueryBuilder('o')
            ->andWhere('o.curriculumProgram = :program')
            ->andWhere('o.code = :code')
            ->setParameter('program', $program->getId(), 'uuid')
            ->setParameter('code', $code)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $outcome;
    }

    public function existsWithPosition(CurriculumTopic $topic, int $position): bool
    {
        return null !== $this->createQueryBuilder('o')
            ->select('1')
            ->andWhere('o.topic = :topic')
            ->andWhere('o.position = :position')
            ->setParameter('topic', $topic->getId(), 'uuid')
            ->setParameter('position', $position)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * One query for every requested code, with program, subject, and topic hydrated.
     *
     * @param list<string> $codes
     *
     * @return list<CurriculumLearningOutcome>
     */
    public function findByCodesWithPlacement(array $codes): array
    {
        if ([] === $codes) {
            return [];
        }

        /** @var list<CurriculumLearningOutcome> $rows */
        $rows = $this->createQueryBuilder('o')
            ->innerJoin('o.curriculumProgram', 'p')
            ->addSelect('p')
            ->innerJoin('p.subject', 's')
            ->addSelect('s')
            ->innerJoin('o.topic', 't')
            ->addSelect('t')
            ->andWhere('o.code IN (:codes)')
            ->setParameter('codes', $codes)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<CurriculumLearningOutcome>
     */
    public function findByTopic(CurriculumTopic $topic): array
    {
        /** @var list<CurriculumLearningOutcome> $rows */
        $rows = $this->createQueryBuilder('o')
            ->andWhere('o.topic = :topic')
            ->setParameter('topic', $topic->getId(), 'uuid')
            ->orderBy('o.position', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<CurriculumLearningOutcome>
     */
    public function findByProgram(CurriculumProgram $program): array
    {
        /** @var list<CurriculumLearningOutcome> $rows */
        $rows = $this->createQueryBuilder('o')
            ->andWhere('o.curriculumProgram = :program')
            ->setParameter('program', $program->getId(), 'uuid')
            ->orderBy('o.position', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Active learning outcomes for a platform subject (UUID select options).
     *
     * @return list<CurriculumLearningOutcome>
     */
    public function findActiveOrderedForSubject(Subject $subject): array
    {
        /** @var list<CurriculumLearningOutcome> $rows */
        $rows = $this->createQueryBuilder('o')
            ->innerJoin('o.curriculumProgram', 'p')
            ->addSelect('p')
            ->andWhere('IDENTITY(p.subject) = :subjectId')
            ->andWhere('o.status = :status')
            ->setParameter('subjectId', $subject->getId(), 'uuid')
            ->setParameter('status', CurriculumContentStatus::Active)
            ->orderBy('o.code', 'ASC')
            ->addOrderBy('o.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Active outcomes that belong to a published program. Draft TYMM imports stay hidden.
     *
     * @return list<CurriculumLearningOutcome>
     */
    public function findActivePublishedOrderedForSubject(Subject $subject): array
    {
        /** @var list<CurriculumLearningOutcome> $rows */
        $rows = $this->createQueryBuilder('o')
            ->innerJoin('o.curriculumProgram', 'p')
            ->addSelect('p')
            ->andWhere('IDENTITY(p.subject) = :subjectId')
            ->andWhere('o.status = :status')
            ->andWhere('p.status = :programStatus')
            ->setParameter('subjectId', $subject->getId(), 'uuid')
            ->setParameter('status', CurriculumContentStatus::Active)
            ->setParameter('programStatus', CurriculumStatus::Published)
            ->orderBy('o.code', 'ASC')
            ->addOrderBy('o.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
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
            'SELECT curriculum_program_id AS program_id, COUNT(*) AS total FROM curriculum_learning_outcomes WHERE curriculum_program_id IN ('.$placeholders.') GROUP BY curriculum_program_id',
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

    public function save(CurriculumLearningOutcome $outcome, bool $flush = true): void
    {
        $this->getEntityManager()->persist($outcome);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
