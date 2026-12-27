<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\NewsArticle;
use App\Enum\NewsArticleStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<NewsArticle>
 */
class NewsArticleRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($registry, NewsArticle::class);
    }

    public function findOneById(Uuid $id): ?NewsArticle
    {
        $article = $this->find($id);

        return $article instanceof NewsArticle ? $article : null;
    }

    public function findOneBySlug(string $slug): ?NewsArticle
    {
        $article = $this->findOneBy(['slug' => $slug]);

        return $article instanceof NewsArticle ? $article : null;
    }

    public function findPublishedBySlug(string $slug): ?NewsArticle
    {
        $article = $this->livePublishedQuery('article')
            ->andWhere('article.slug = :slug')
            ->setParameter('slug', $slug)
            ->getQuery()
            ->getOneOrNullResult();

        return $article instanceof NewsArticle ? $article : null;
    }

    /**
     * @return list<NewsArticle>
     */
    public function findRecent(int $limit, ?NewsArticleStatus $status = null): array
    {
        $qb = $this->createQueryBuilder('article')
            ->leftJoin('article.category', 'category')->addSelect('category')
            ->orderBy('article.updatedAt', 'DESC')
            ->setMaxResults($limit);
        if (null !== $status) {
            $qb->andWhere('article.status = :status')->setParameter('status', $status);
        }

        /** @var list<NewsArticle> $articles */
        $articles = $qb->getQuery()->getResult();

        return $articles;
    }

    /**
     * Haber sayısı, durum değerine göre (draft, in_review, published, archived).
     *
     * @return array<string, int>
     */
    public function countByStatus(): array
    {
        /** @var list<array{status: NewsArticleStatus|string, total: int|string}> $rows */
        $rows = $this->createQueryBuilder('article')
            ->select('article.status AS status, COUNT(article.id) AS total')
            ->groupBy('article.status')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach (NewsArticleStatus::cases() as $case) {
            $counts[$case->value] = 0;
        }
        foreach ($rows as $row) {
            $key = $row['status'] instanceof NewsArticleStatus ? $row['status']->value : (string) $row['status'];
            $counts[$key] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @return list<NewsArticle>
     */
    public function findPublished(int $limit): array
    {
        /** @var list<NewsArticle> $articles */
        $articles = $this->livePublishedQuery('article')
            ->orderBy('article.publishedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $articles;
    }

    /**
     * Public list page, newest first, optionally one category.
     *
     * @return array{total: int, page: int, lastPage: int, articles: list<NewsArticle>}
     */
    public function listPublicPage(int $requestedPage, int $pageSize, ?\App\Entity\NewsCategory $category): array
    {
        $countQb = $this->livePublishedQuery('a')
            ->select('COUNT(a.id)');
        if (null !== $category) {
            $countQb->andWhere('IDENTITY(a.category) = :category')->setParameter('category', $category->getId(), 'uuid');
        }
        $total = (int) $countQb->getQuery()->getSingleScalarResult();
        $size = max(1, min(50, $pageSize));
        $lastPage = max(1, intdiv(max(0, $total - 1), $size) + 1);
        $page = max(1, min($lastPage, $requestedPage));

        $listQb = $this->livePublishedQuery('a')
            ->leftJoin('a.category', 'c')->addSelect('c')
            ->orderBy('a.publishedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setFirstResult(($page - 1) * $size)
            ->setMaxResults($size);
        if (null !== $category) {
            $listQb->andWhere('IDENTITY(a.category) = :category')->setParameter('category', $category->getId(), 'uuid');
        }
        /** @var list<NewsArticle> $articles */
        $articles = $listQb->getQuery()->getResult();

        return ['total' => $total, 'page' => $page, 'lastPage' => $lastPage, 'articles' => $articles];
    }

    /**
     * @return list<NewsArticle>
     */
    public function findPublishedSitemapEntries(): array
    {
        /** @var list<NewsArticle> $articles */
        $articles = $this->livePublishedQuery('article')
            ->orderBy('article.publishedAt', 'DESC')
            ->addOrderBy('article.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $articles;
    }

    private function livePublishedQuery(string $alias): QueryBuilder
    {
        return $this->createQueryBuilder($alias)
            ->andWhere($alias.'.status = :status')
            ->andWhere($alias.'.publishedAt IS NOT NULL')
            ->andWhere($alias.'.publishedAt <= :now')
            ->setParameter('status', NewsArticleStatus::Published)
            ->setParameter('now', $this->clock->now());
    }
}
