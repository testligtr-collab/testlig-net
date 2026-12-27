<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QnaContentReport;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaContentReportStatus;
use App\Enum\QnaContentReportTarget;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<QnaContentReport>
 */
class QnaContentReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QnaContentReport::class);
    }

    public function findFreshById(Uuid $id): ?QnaContentReport
    {
        $report = $this->createQueryBuilder('r')
            ->andWhere('r.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $report instanceof QnaContentReport ? $report : null;
    }

    public function existsFor(User $reporter, QnaQuestion $question, QnaContentReportTarget $target): bool
    {
        $id = $this->createQueryBuilder('r')
            ->select('r.id')
            ->andWhere('IDENTITY(r.reporter) = :reporterId')
            ->andWhere('IDENTITY(r.question) = :questionId')
            ->andWhere('r.target = :target')
            ->setParameter('reporterId', $reporter->getId(), 'uuid')
            ->setParameter('questionId', $question->getId(), 'uuid')
            ->setParameter('target', $target)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $id;
    }

    /**
     * @return list<QnaContentReport>
     */
    public function listByStatus(?QnaContentReportStatus $status, int $limit = 50): array
    {
        $qb = $this->createQueryBuilder('r')
            ->innerJoin('r.question', 'q')->addSelect('q')
            ->leftJoin('r.answer', 'a')->addSelect('a')
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults(max(1, $limit));

        if ($status instanceof QnaContentReportStatus) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        }

        /** @var list<QnaContentReport> $rows */
        $rows = $qb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $rows;
    }

    public function countOpen(): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.status = :status')
            ->setParameter('status', QnaContentReportStatus::Open)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
