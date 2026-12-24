<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Classroom;
use App\Entity\StudentNote;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StudentNote>
 */
class StudentNoteRepository extends ServiceEntityRepository
{
    public const LIMIT = 100;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StudentNote::class);
    }

    /**
     * @return list<StudentNote>
     */
    public function forStudent(User $student): array
    {
        /** @var list<StudentNote> $rows */
        $rows = $this->createQueryBuilder('n')
            ->addSelect('a', 'c')
            ->innerJoin('n.author', 'a')
            ->innerJoin('n.classroom', 'c')
            ->andWhere('n.student = :s')->setParameter('s', $student->getId(), 'uuid')
            ->orderBy('n.createdAt', 'DESC')
            ->setMaxResults(self::LIMIT)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<StudentNote>
     */
    public function forClassroom(Classroom $classroom, ?User $author): array
    {
        $qb = $this->createQueryBuilder('n')
            ->addSelect('s', 'a')
            ->innerJoin('n.student', 's')
            ->innerJoin('n.author', 'a')
            ->andWhere('n.classroom = :c')->setParameter('c', $classroom->getId(), 'uuid')
            ->orderBy('n.createdAt', 'DESC')
            ->setMaxResults(self::LIMIT);
        if (null !== $author) {
            $qb->andWhere('n.author = :a')->setParameter('a', $author->getId(), 'uuid');
        }
        /** @var list<StudentNote> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    public function unreadCount(User $student): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.student = :s')->setParameter('s', $student->getId(), 'uuid')
            ->andWhere('n.readAt IS NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
