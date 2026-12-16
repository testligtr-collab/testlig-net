<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\FeedbackPage;
use App\Entity\FeedbackSubmission;
use App\Entity\User;
use App\Enum\FeedbackStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<FeedbackSubmission>
 */
class FeedbackSubmissionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FeedbackSubmission::class);
    }

    public function findFreshById(Uuid $id): ?FeedbackSubmission
    {
        $feedback = $this->createQueryBuilder('f')
            ->andWhere('f.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $feedback instanceof FeedbackSubmission ? $feedback : null;
    }

    public function findOwnedById(User $owner, Uuid $id): ?FeedbackSubmission
    {
        $feedback = $this->createQueryBuilder('f')
            ->andWhere('f.id = :id')
            ->andWhere('IDENTITY(f.owner) = :owner')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('owner', $owner->getId(), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $feedback instanceof FeedbackSubmission ? $feedback : null;
    }

    public function findForTransitionLocked(Uuid $id): ?FeedbackSubmission
    {
        $feedback = $this->createQueryBuilder('f')
            ->andWhere('f.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $feedback instanceof FeedbackSubmission ? $feedback : null;
    }

    /**
     * Plain DBAL read so it stays usable after an ORM unique-violation rollback closed the EntityManager.
     */
    public function findIdByOwnerAndToken(Uuid $ownerId, string $requestToken): ?Uuid
    {
        $raw = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM feedback_submissions WHERE owner_id = :owner AND request_token = :token LIMIT 1',
            ['owner' => $ownerId->toBinary(), 'token' => $requestToken],
        );

        return \is_string($raw) && 16 === \strlen($raw) ? Uuid::fromBinary($raw) : null;
    }

    public function ownerPage(User $owner, int $requestedPage, int $pageSize): FeedbackPage
    {
        $total = (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->andWhere('IDENTITY(f.owner) = :owner')
            ->setParameter('owner', $owner->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();

        $qb = $this->createQueryBuilder('f')
            ->andWhere('IDENTITY(f.owner) = :owner')
            ->setParameter('owner', $owner->getId(), 'uuid');

        return $this->slice($qb, $total, $requestedPage, $pageSize);
    }

    /**
     * One status per page, or new + reviewed when $status is null; spam only appears when asked for.
     */
    public function adminPage(?FeedbackStatus $status, int $requestedPage, int $pageSize): FeedbackPage
    {
        $statuses = null === $status
            ? [FeedbackStatus::New->value, FeedbackStatus::Reviewed->value]
            : [$status->value];

        $total = (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->andWhere('f.status IN (:statuses)')
            ->setParameter('statuses', $statuses)
            ->getQuery()
            ->getSingleScalarResult();

        $qb = $this->createQueryBuilder('f')
            ->andWhere('f.status IN (:statuses)')
            ->setParameter('statuses', $statuses);

        return $this->slice($qb, $total, $requestedPage, $pageSize);
    }

    /**
     * @return array{new: int, reviewed: int, spam: int}
     */
    public function countByStatus(): array
    {
        /** @var list<array{status: mixed, total: mixed}> $rows */
        $rows = $this->createQueryBuilder('f')
            ->select('f.status AS status', 'COUNT(f.id) AS total')
            ->groupBy('f.status')
            ->getQuery()
            ->getArrayResult();

        $counts = ['new' => 0, 'reviewed' => 0, 'spam' => 0];
        foreach ($rows as $row) {
            $status = $row['status'] instanceof FeedbackStatus
                ? $row['status']
                : FeedbackStatus::tryFrom(\is_string($row['status']) ? $row['status'] : '');
            if (null !== $status) {
                $counts[$status->value] = (int) $row['total'];
            }
        }

        return $counts;
    }

    private function slice(QueryBuilder $qb, int $total, int $requestedPage, int $pageSize): FeedbackPage
    {
        $pageSize = max(1, $pageSize);
        $lastPage = max(1, intdiv(max(0, $total - 1), $pageSize) + 1);
        $page = min($lastPage, max(1, $requestedPage));

        /** @var list<FeedbackSubmission> $rows */
        $rows = $qb
            ->orderBy('f.createdAt', 'DESC')
            ->addOrderBy('f.id', 'DESC')
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return new FeedbackPage($rows, $total, $page, $lastPage, $pageSize);
    }
}
