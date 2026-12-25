<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\NewsArticle;
use App\Enum\NewsArticleStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<NewsArticle>
 */
class NewsArticleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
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
        $article = $this->findOneBy([
            'slug' => $slug,
            'status' => NewsArticleStatus::Published,
        ]);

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
        $articles = $this->createQueryBuilder('article')
            ->andWhere('article.status = :status')
            ->setParameter('status', NewsArticleStatus::Published)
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
        $countQb = $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.status = :status')
            ->setParameter('status', NewsArticleStatus::Published);
        if (null !== $category) {
            $countQb->andWhere('IDENTITY(a.category) = :category')->setParameter('category', $category->getId(), 'uuid');
        }
        $total = (int) $countQb->getQuery()->getSingleScalarResult();
        $size = max(1, min(50, $pageSize));
        $lastPage = max(1, intdiv(max(0, $total - 1), $size) + 1);
        $page = max(1, min($lastPage, $requestedPage));

        $listQb = $this->createQueryBuilder('a')
            ->leftJoin('a.category', 'c')->addSelect('c')
            ->andWhere('a.status = :status')
            ->setParameter('status', NewsArticleStatus::Published)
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
}
