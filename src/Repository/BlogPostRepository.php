<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BlogCategory;
use App\Entity\BlogPost;
use App\Enum\BlogPostStatus;
use App\Service\Admin\AdminPagination;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<BlogPost>
 */
class BlogPostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BlogPost::class);
    }

    public function findOneById(Uuid $id): ?BlogPost
    {
        /** @var BlogPost|null $post */
        $post = $this->createQueryBuilder('p')
            ->leftJoin('p.category', 'c')->addSelect('c')
            ->andWhere('p.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $post instanceof BlogPost ? $post : null;
    }

    public function findOneBySlug(string $slug): ?BlogPost
    {
        $post = $this->findOneBy(['slug' => $slug]);

        return $post instanceof BlogPost ? $post : null;
    }

    public function findOneByCreateToken(string $createToken): ?BlogPost
    {
        $post = $this->findOneBy(['createToken' => $createToken]);

        return $post instanceof BlogPost ? $post : null;
    }

    public function findPublishedBySlug(string $slug): ?BlogPost
    {
        /** @var BlogPost|null $post */
        $post = $this->createQueryBuilder('p')
            ->leftJoin('p.category', 'c')->addSelect('c')
            ->andWhere('p.slug = :slug')
            ->andWhere('p.status = :status')
            ->setParameter('slug', $slug)
            ->setParameter('status', BlogPostStatus::Published)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $post instanceof BlogPost ? $post : null;
    }

    /**
     * @return list<BlogPost>
     */
    public function findPublishedSitemapEntries(): array
    {
        /** @var list<BlogPost> $posts */
        $posts = $this->createQueryBuilder('p')
            ->andWhere('p.status = :status')
            ->setParameter('status', BlogPostStatus::Published)
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $posts;
    }

    /**
     * @return array{
     *     totalAll: int,
     *     draftCount: int,
     *     publishedCount: int,
     *     unpublishedCount: int,
     *     filteredTotal: int,
     *     page: int,
     *     lastPage: int,
     *     posts: list<BlogPost>
     * }
     */
    public function listAdminPage(
        int $requestedPage = 1,
        int $pageSize = AdminPagination::DEFAULT_PAGE_SIZE,
        ?BlogPostStatus $statusFilter = null,
        ?Uuid $categoryId = null,
    ): array {
        $countQb = $this->createQueryBuilder('p')
            ->select('p.status AS status', 'COUNT(p.id) AS total')
            ->groupBy('p.status');

        if (null !== $categoryId) {
            $countQb->andWhere('IDENTITY(p.category) = :categoryId')
                ->setParameter('categoryId', $categoryId, 'uuid');
        }

        /** @var list<array{status: mixed, total: mixed}> $countRows */
        $countRows = $countQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getArrayResult();

        $draftCount = 0;
        $publishedCount = 0;
        $unpublishedCount = 0;
        foreach ($countRows as $row) {
            $status = $row['status'];
            $count = (int) $row['total'];
            if (BlogPostStatus::Draft === $status || BlogPostStatus::Draft->value === $status) {
                $draftCount = $count;
            } elseif (BlogPostStatus::Published === $status || BlogPostStatus::Published->value === $status) {
                $publishedCount = $count;
            } elseif (BlogPostStatus::Unpublished === $status || BlogPostStatus::Unpublished->value === $status) {
                $unpublishedCount = $count;
            }
        }
        $totalAll = $draftCount + $publishedCount + $unpublishedCount;

        $filteredTotal = match ($statusFilter) {
            BlogPostStatus::Draft => $draftCount,
            BlogPostStatus::Published => $publishedCount,
            BlogPostStatus::Unpublished => $unpublishedCount,
            null => $totalAll,
        };

        $normalizedSize = AdminPagination::normalizePageSize($pageSize);
        $lastPage = max(1, intdiv(max(0, $filteredTotal - 1), $normalizedSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage($requestedPage));

        $listQb = $this->createQueryBuilder('p')
            ->leftJoin('p.category', 'c')->addSelect('c')
            ->orderBy('p.updatedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $normalizedSize))
            ->setMaxResults($normalizedSize);

        if (null !== $statusFilter) {
            $listQb->andWhere('p.status = :status')
                ->setParameter('status', $statusFilter);
        }
        if (null !== $categoryId) {
            $listQb->andWhere('IDENTITY(p.category) = :categoryId')
                ->setParameter('categoryId', $categoryId, 'uuid');
        }

        /** @var list<BlogPost> $posts */
        $posts = $listQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return [
            'totalAll' => $totalAll,
            'draftCount' => $draftCount,
            'publishedCount' => $publishedCount,
            'unpublishedCount' => $unpublishedCount,
            'filteredTotal' => $filteredTotal,
            'page' => $page,
            'lastPage' => $lastPage,
            'posts' => $posts,
        ];
    }

    /**
     * @return array{
     *     total: int,
     *     page: int,
     *     lastPage: int,
     *     posts: list<BlogPost>
     * }
     */
    public function listPublicPage(
        int $requestedPage = 1,
        int $pageSize = 12,
        ?BlogCategory $category = null,
    ): array {
        $countQb = $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.status = :status')
            ->setParameter('status', BlogPostStatus::Published);

        if ($category instanceof BlogCategory) {
            $countQb->andWhere('IDENTITY(p.category) = :categoryId')
                ->setParameter('categoryId', $category->getId(), 'uuid');
        }

        $total = (int) $countQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getSingleScalarResult();

        $normalizedSize = max(1, min(50, $pageSize));
        $lastPage = max(1, intdiv(max(0, $total - 1), $normalizedSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage($requestedPage));

        $listQb = $this->createQueryBuilder('p')
            ->leftJoin('p.category', 'c')->addSelect('c')
            ->andWhere('p.status = :status')
            ->setParameter('status', BlogPostStatus::Published)
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $normalizedSize))
            ->setMaxResults($normalizedSize);

        if ($category instanceof BlogCategory) {
            $listQb->andWhere('IDENTITY(p.category) = :categoryId')
                ->setParameter('categoryId', $category->getId(), 'uuid');
        }

        /** @var list<BlogPost> $posts */
        $posts = $listQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return [
            'total' => $total,
            'page' => $page,
            'lastPage' => $lastPage,
            'posts' => $posts,
        ];
    }
}
