<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QnaAnswer;
use App\Entity\QnaQuestion;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<QnaAnswer>
 */
class QnaAnswerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QnaAnswer::class);
    }

    public function findOneByQuestion(QnaQuestion $question): ?QnaAnswer
    {
        /** @var QnaAnswer|null $answer */
        $answer = $this->createQueryBuilder('a')
            ->andWhere('a.question = :question')
            ->setParameter('question', $question->getId(), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $answer;
    }
}
