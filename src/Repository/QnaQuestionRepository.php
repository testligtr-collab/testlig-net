<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QnaQuestion;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<QnaQuestion>
 */
class QnaQuestionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QnaQuestion::class);
    }
}
