<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TigiAnswer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TigiAnswer>
 */
class TigiAnswerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TigiAnswer::class);
    }

    public function findOneBySourceId(string $sourceId): ?TigiAnswer
    {
        $answer = $this->findOneBy(['sourceId' => $sourceId]);

        return $answer instanceof TigiAnswer ? $answer : null;
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('answer')
            ->select('COUNT(answer.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
