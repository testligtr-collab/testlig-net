<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QnaExpertSubjectActiveGuard;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<QnaExpertSubjectActiveGuard>
 */
class QnaExpertSubjectActiveGuardRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QnaExpertSubjectActiveGuard::class);
    }

    public function findFor(Uuid $expertId, Uuid $subjectId): ?QnaExpertSubjectActiveGuard
    {
        $result = $this->createQueryBuilder('g')
            ->andWhere('g.expert = :expertId')
            ->andWhere('g.canonicalSubject = :subjectId')
            ->setParameter('expertId', $expertId, 'uuid')
            ->setParameter('subjectId', $subjectId, 'uuid')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $result instanceof QnaExpertSubjectActiveGuard ? $result : null;
    }

    public function save(QnaExpertSubjectActiveGuard $guard, bool $flush = true): void
    {
        $em = $this->getEntityManager();
        $em->persist($guard);
        if ($flush) {
            $em->flush();
        }
    }

    public function remove(QnaExpertSubjectActiveGuard $guard, bool $flush = true): void
    {
        $em = $this->getEntityManager();
        $em->remove($guard);
        if ($flush) {
            $em->flush();
        }
    }
}
