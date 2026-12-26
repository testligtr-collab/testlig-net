<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CatalogTopic;
use App\Entity\VideoLibraryItem;
use App\Enum\CatalogPublicationStatus;
use App\Enum\GradeLevel;
use App\Enum\VideoLibraryStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<VideoLibraryItem>
 */
final class VideoLibraryItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VideoLibraryItem::class);
    }

    public function findOneById(Uuid $id): ?VideoLibraryItem
    {
        return $this->find($id);
    }

    /**
     * @return list<VideoLibraryItem>
     */
    public function listAdmin(): array
    {
        /** @var list<VideoLibraryItem> $rows */
        $rows = $this->createQueryBuilder('v')
            ->addSelect('t', 'u', 's')
            ->innerJoin('v.topic', 't')
            ->innerJoin('t.unit', 'u')
            ->innerJoin('u.subject', 's')
            ->orderBy('v.createdAt', 'DESC')
            ->addOrderBy('v.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<VideoLibraryItem>
     */
    public function findPublishedByTopic(CatalogTopic $topic): array
    {
        /** @var list<VideoLibraryItem> $rows */
        $rows = $this->createQueryBuilder('v')
            ->andWhere('v.topic = :topic')
            ->andWhere('v.status = :status')
            ->setParameter('topic', $topic->getId(), 'uuid')
            ->setParameter('status', VideoLibraryStatus::Published)
            ->orderBy('v.publishedAt', 'ASC')
            ->addOrderBy('v.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<VideoLibraryItem>
     */
    public function findPublishedForGrade(GradeLevel $grade): array
    {
        /** @var list<VideoLibraryItem> $rows */
        $rows = $this->createQueryBuilder('v')
            ->addSelect('t', 'u', 's')
            ->innerJoin('v.topic', 't')
            ->innerJoin('t.unit', 'u')
            ->innerJoin('u.subject', 's')
            ->andWhere('v.status = :published')
            ->andWhere('t.status = :catalogPublished')
            ->andWhere('u.status = :catalogPublished')
            ->andWhere('s.status = :catalogPublished')
            ->andWhere('s.gradeLevel = :grade')
            ->setParameter('published', VideoLibraryStatus::Published)
            ->setParameter('catalogPublished', CatalogPublicationStatus::Published)
            ->setParameter('grade', $grade)
            ->orderBy('s.position', 'ASC')
            ->addOrderBy('t.position', 'ASC')
            ->addOrderBy('v.publishedAt', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
