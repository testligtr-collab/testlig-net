<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Institution;
use App\Entity\Question;
use App\Entity\QuestionReport;
use App\Entity\User;
use App\Enum\QuestionReportStatus;
use App\Enum\QuestionScope;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<QuestionReport>
 */
class QuestionReportRepository extends ServiceEntityRepository
{
    public const LIST_LIMIT = 200;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuestionReport::class);
    }

    public function existsFor(Question $question, User $reporter): bool
    {
        return null !== $this->createQueryBuilder('r')
            ->select('r.id')
            ->andWhere('r.question = :question')
            ->andWhere('r.reporter = :reporter')
            ->setParameter('question', $question->getId(), 'uuid')
            ->setParameter('reporter', $reporter->getId(), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<QuestionReport>
     */
    public function openForPlatform(): array
    {
        /** @var list<QuestionReport> $rows */
        $rows = $this->openQuery()
            ->andWhere('q.scope = :scope')
            ->setParameter('scope', QuestionScope::Platform)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<QuestionReport>
     */
    public function openForInstitution(Institution $institution): array
    {
        /** @var list<QuestionReport> $rows */
        $rows = $this->openQuery()
            ->andWhere('q.scope = :scope')
            ->andWhere('q.institution = :institution')
            ->setParameter('scope', QuestionScope::Institution)
            ->setParameter('institution', $institution->getId(), 'uuid')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function countOpenForPlatform(): int
    {
        return (int) $this->countQuery()
            ->andWhere('q.scope = :scope')
            ->setParameter('scope', QuestionScope::Platform)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countOpenForInstitution(Institution $institution): int
    {
        return (int) $this->countQuery()
            ->andWhere('q.scope = :scope')
            ->andWhere('q.institution = :institution')
            ->setParameter('scope', QuestionScope::Institution)
            ->setParameter('institution', $institution->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<QuestionReport>
     */
    public function openForQuestion(Question $question): array
    {
        /** @var list<QuestionReport> $rows */
        $rows = $this->createQueryBuilder('r')
            ->andWhere('r.question = :question')
            ->andWhere('r.status = :status')
            ->setParameter('question', $question->getId(), 'uuid')
            ->setParameter('status', QuestionReportStatus::Open)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    private function openQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->addSelect('q', 'rev')
            ->innerJoin('r.question', 'q')
            ->innerJoin('r.questionRevision', 'rev')
            ->andWhere('r.status = :status')
            ->setParameter('status', QuestionReportStatus::Open)
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults(self::LIST_LIMIT);
    }

    private function countQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->innerJoin('r.question', 'q')
            ->andWhere('r.status = :status')
            ->setParameter('status', QuestionReportStatus::Open);
    }
}
