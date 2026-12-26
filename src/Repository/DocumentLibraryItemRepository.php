<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DocumentLibraryItem;
use App\Entity\User;
use App\Enum\DocumentLibraryStatus;
use App\Enum\GradeLevel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<DocumentLibraryItem>
 */
class DocumentLibraryItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentLibraryItem::class);
    }

    public function save(DocumentLibraryItem $item, bool $flush = true): void
    {
        $this->getEntityManager()->persist($item);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function findOneById(Uuid $id): ?DocumentLibraryItem
    {
        return $this->find($id);
    }

    /**
     * @return list<DocumentLibraryItem>
     */
    public function findOwnedBy(User $actor): array
    {
        /** @var list<DocumentLibraryItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->addSelect('s', 't', 'a')
            ->innerJoin('i.subject', 's')
            ->innerJoin('i.catalogTopic', 't')
            ->innerJoin('i.documentAsset', 'a')
            ->andWhere('i.createdBy = :actor')
            ->setParameter('actor', $actor->getId(), 'uuid')
            ->orderBy('i.createdAt', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<DocumentLibraryItem>
     */
    public function findForAdmin(?DocumentLibraryStatus $status): array
    {
        $qb = $this->createQueryBuilder('i')
            ->addSelect('s', 't', 'a', 'u')
            ->innerJoin('i.subject', 's')
            ->innerJoin('i.catalogTopic', 't')
            ->innerJoin('i.documentAsset', 'a')
            ->innerJoin('i.createdBy', 'u')
            ->orderBy('i.createdAt', 'ASC')
            ->addOrderBy('i.id', 'ASC');
        if (null !== $status) {
            $qb->andWhere('i.status = :status')->setParameter('status', $status);
        }

        /** @var list<DocumentLibraryItem> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    /**
     * @return list<DocumentLibraryItem>
     */
    public function findPublishedByGrade(GradeLevel $grade): array
    {
        /** @var list<DocumentLibraryItem> $rows */
        $rows = $this->createQueryBuilder('i')
            ->addSelect('s', 't', 'u', 'c', 'a', 'inst')
            ->innerJoin('i.subject', 's')
            ->innerJoin('i.catalogTopic', 't')
            ->innerJoin('t.unit', 'u')
            ->innerJoin('u.subject', 'c')
            ->innerJoin('i.documentAsset', 'a')
            ->leftJoin('i.institution', 'inst')
            ->andWhere('i.status = :status')
            ->andWhere('i.gradeLevel = :grade')
            ->setParameter('status', DocumentLibraryStatus::Published)
            ->setParameter('grade', $grade)
            ->orderBy('i.publishedAt', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
