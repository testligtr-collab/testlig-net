<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QnaQuestion;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<QnaQuestion>
 */
class QnaQuestionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QnaQuestion::class);
    }

    public function findFreshById(Uuid $id): ?QnaQuestion
    {
        $question = $this->createQueryBuilder('q')
            ->andWhere('q.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $question instanceof QnaQuestion ? $question : null;
    }

    public function countCreatedByStudentBetween(Uuid $studentId, \DateTimeImmutable $fromInclusive, \DateTimeImmutable $toExclusive): int
    {
        return (int) $this->createQueryBuilder('q')
            ->select('COUNT(q.id)')
            ->andWhere('IDENTITY(q.student) = :studentId')
            ->andWhere('q.createdAt >= :fromInclusive')
            ->andWhere('q.createdAt < :toExclusive')
            ->setParameter('studentId', $studentId, 'uuid')
            ->setParameter('fromInclusive', $fromInclusive)
            ->setParameter('toExclusive', $toExclusive)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
