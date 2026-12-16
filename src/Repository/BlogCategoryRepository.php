<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BlogCategory;
use App\Entity\BlogPost;
use App\Enum\BlogPostStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<BlogCategory>
 */
class BlogCategoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BlogCategory::class);
    }

    public function findOneById(Uuid $id): ?BlogCategory
    {
        $category = $this->find($id);

        return $category instanceof BlogCategory ? $category : null;
    }

    public function findOneBySlug(string $slug): ?BlogCategory
    {
        $category = $this->findOneBy(['slug' => $slug]);

        return $category instanceof BlogCategory ? $category : null;
    }

    /**
     * @return list<BlogCategory>
     */
    public function findAllOrdered(): array
    {
        /** @var list<BlogCategory> $categories */
        $categories = $this->createQueryBuilder('c')
            ->orderBy('c.name', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $categories;
    }

    /**
     * @return list<BlogCategory>
     */
    public function findWithPublishedPosts(): array
    {
        /** @var list<BlogCategory> $categories */
        $categories = $this->createQueryBuilder('c')
            ->andWhere(
                \sprintf(
                    'EXISTS (SELECT 1 FROM %s p WHERE p.category = c AND p.status = :publishedStatus)',
                    BlogPost::class,
                ),
            )
            ->setParameter('publishedStatus', BlogPostStatus::Published)
            ->orderBy('c.name', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $categories;
    }
}
