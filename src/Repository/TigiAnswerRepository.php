<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TigiAnswer;
use App\Enum\TigiSection;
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

    /**
     * @return list<TigiAnswer>
     */
    public function search(TigiSection $section, string $query, ?bool $active, ?bool $needsReview): array
    {
        $builder = $this->createQueryBuilder('answer')
            ->andWhere('answer.section = :section')
            ->setParameter('section', $section)
            ->orderBy('answer.position', 'ASC')
            ->addOrderBy('answer.sourceId', 'ASC');
        if ('' !== $query) {
            $builder
                ->andWhere('answer.question LIKE :query OR answer.sourceId LIKE :query OR answer.answer LIKE :query')
                ->setParameter('query', '%'.$query.'%');
        }
        if (null !== $active) {
            $builder->andWhere('answer.active = :active')->setParameter('active', $active);
        }
        if (null !== $needsReview) {
            $builder->andWhere('answer.needsReview = :needsReview')->setParameter('needsReview', $needsReview);
        }

        /** @var list<TigiAnswer> $rows */
        $rows = $builder->getQuery()->getResult();

        return $rows;
    }

    /**
     * @return list<TigiAnswer>
     */
    public function findActiveForSections(TigiSection ...$sections): array
    {
        if ([] === $sections) {
            return [];
        }

        /** @var list<TigiAnswer> $rows */
        $rows = $this->createQueryBuilder('answer')
            ->andWhere('answer.section IN (:sections)')
            ->andWhere('answer.active = true')
            ->setParameter('sections', $sections)
            ->orderBy('answer.position', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
