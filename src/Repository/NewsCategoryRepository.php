<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\NewsCategory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<NewsCategory>
 */
class NewsCategoryRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($registry, NewsCategory::class);
    }

    public function findOneById(Uuid $id): ?NewsCategory
    {
        $category = $this->find($id);

        return $category instanceof NewsCategory ? $category : null;
    }

    /**
     * @return list<NewsCategory>
     */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['name' => 'ASC']);
    }

    public function findOneBySlug(string $slug): ?NewsCategory
    {
        $category = $this->findOneBy(['slug' => $slug]);

        return $category instanceof NewsCategory ? $category : null;
    }

    /**
     * @return list<NewsCategory>
     */
    public function findWithPublishedArticles(): array
    {
        /** @var list<NewsCategory> $rows */
        $rows = $this->createQueryBuilder('c')
            ->andWhere(\sprintf('EXISTS (SELECT 1 FROM %s a WHERE a.category = c AND a.status = :published AND a.publishedAt IS NOT NULL AND a.publishedAt <= :now)', \App\Entity\NewsArticle::class))
            ->setParameter('published', \App\Enum\NewsArticleStatus::Published)
            ->setParameter('now', $this->clock->now())
            ->orderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
