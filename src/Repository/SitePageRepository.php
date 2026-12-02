<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SitePage;
use App\Enum\SitePageStatus;
use App\Service\Admin\AdminPagination;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<SitePage>
 */
class SitePageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SitePage::class);
    }

    public function findOneById(Uuid $id): ?SitePage
    {
        /** @var SitePage|null $page */
        $page = $this->createQueryBuilder('p')
            ->andWhere('p.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $page instanceof SitePage ? $page : null;
    }

    public function findOneBySlug(string $slug): ?SitePage
    {
        $page = $this->findOneBy(['slug' => $slug]);

        return $page instanceof SitePage ? $page : null;
    }

    public function findOneByCreateToken(string $createToken): ?SitePage
    {
        $page = $this->findOneBy(['createToken' => $createToken]);

        return $page instanceof SitePage ? $page : null;
    }

    public function findPublishedBySlug(string $slug): ?SitePage
    {
        /** @var SitePage|null $page */
        $page = $this->createQueryBuilder('p')
            ->andWhere('p.slug = :slug')
            ->andWhere('p.status = :status')
            ->setParameter('slug', $slug)
            ->setParameter('status', SitePageStatus::Published)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $page instanceof SitePage ? $page : null;
    }

    /**
     * Loads many pages in a single query for menu/footer placement resolution and save-time
     * publication checks. The returned map is keyed by the RFC 4122 page id.
     *
     * @param list<Uuid> $ids
     *
     * @return array<string, SitePage>
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<SitePage> $pages */
        $pages = $this->createQueryBuilder('p')
            ->andWhere('p.id IN (:ids)')
            // Binary UUID lists do not bind through an untyped or "uuid[]" DQL parameter.
            ->setParameter('ids', self::toBinaries($ids), ArrayParameterType::BINARY)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        $byId = [];
        foreach ($pages as $page) {
            $byId[$page->getId()->toRfc4122()] = $page;
        }

        return $byId;
    }

    /**
     * Loads pages with write locks inside the caller's transaction so a page cannot be
     * unpublished between the menu/footer save-time publication check and the layout write.
     *
     * @param list<Uuid> $ids
     *
     * @return array<string, SitePage>
     */
    public function findByIdsForUpdate(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<SitePage> $pages */
        $pages = $this->createQueryBuilder('p')
            ->andWhere('p.id IN (:ids)')
            ->setParameter('ids', self::toBinaries($ids), ArrayParameterType::BINARY)
            ->getQuery()
            ->setLockMode(\Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        $byId = [];
        foreach ($pages as $page) {
            $byId[$page->getId()->toRfc4122()] = $page;
        }

        return $byId;
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private static function toBinaries(array $ids): array
    {
        return array_map(static fn (Uuid $id): string => $id->toBinary(), $ids);
    }

    /**
     * Published pages offered by the menu/footer page picker, in a deterministic order.
     *
     * @return list<SitePage>
     */
    public function findPublishedPickerList(): array
    {
        /** @var list<SitePage> $pages */
        $pages = $this->createQueryBuilder('p')
            ->andWhere('p.status = :status')
            ->setParameter('status', SitePageStatus::Published)
            ->orderBy('p.title', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $pages;
    }

    /**
     * @return list<SitePage>
     */
    public function findPublishedSitemapEntries(): array
    {
        /** @var list<SitePage> $pages */
        $pages = $this->createQueryBuilder('p')
            ->andWhere('p.status = :status')
            ->setParameter('status', SitePageStatus::Published)
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $pages;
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
     *     pages: list<SitePage>
     * }
     */
    public function listAdminPage(
        int $requestedPage = 1,
        int $pageSize = AdminPagination::DEFAULT_PAGE_SIZE,
        ?SitePageStatus $statusFilter = null,
    ): array {
        /** @var list<array{status: mixed, total: mixed}> $countRows */
        $countRows = $this->createQueryBuilder('p')
            ->select('p.status AS status', 'COUNT(p.id) AS total')
            ->groupBy('p.status')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getArrayResult();

        $draftCount = 0;
        $publishedCount = 0;
        $unpublishedCount = 0;
        foreach ($countRows as $row) {
            $status = $row['status'];
            $count = (int) $row['total'];
            if (SitePageStatus::Draft === $status || SitePageStatus::Draft->value === $status) {
                $draftCount = $count;
            } elseif (SitePageStatus::Published === $status || SitePageStatus::Published->value === $status) {
                $publishedCount = $count;
            } elseif (SitePageStatus::Unpublished === $status || SitePageStatus::Unpublished->value === $status) {
                $unpublishedCount = $count;
            }
        }
        $totalAll = $draftCount + $publishedCount + $unpublishedCount;

        $filteredTotal = match ($statusFilter) {
            SitePageStatus::Draft => $draftCount,
            SitePageStatus::Published => $publishedCount,
            SitePageStatus::Unpublished => $unpublishedCount,
            null => $totalAll,
        };

        $normalizedSize = AdminPagination::normalizePageSize($pageSize);
        $lastPage = max(1, intdiv(max(0, $filteredTotal - 1), $normalizedSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage($requestedPage));

        $listQb = $this->createQueryBuilder('p')
            ->orderBy('p.updatedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $normalizedSize))
            ->setMaxResults($normalizedSize);

        if (null !== $statusFilter) {
            $listQb->andWhere('p.status = :status')
                ->setParameter('status', $statusFilter);
        }

        /** @var list<SitePage> $pages */
        $pages = $listQb->getQuery()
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
            'pages' => $pages,
        ];
    }
}
