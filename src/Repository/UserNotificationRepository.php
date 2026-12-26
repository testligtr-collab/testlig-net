<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use App\Entity\UserNotification;
use App\Enum\NotificationType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<UserNotification>
 */
final class UserNotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserNotification::class);
    }

    public function findOwned(Uuid $id, User $recipient): ?UserNotification
    {
        $row = $this->createQueryBuilder('n')
            ->andWhere('n.id = :id')
            ->andWhere('IDENTITY(n.recipient) = :recipient')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('recipient', $recipient->getId(), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row instanceof UserNotification ? $row : null;
    }

    public function findByIdempotencyKey(string $key): ?UserNotification
    {
        $row = $this->findOneBy(['idempotencyKey' => $key]);

        return $row instanceof UserNotification ? $row : null;
    }

    /**
     * @param list<string> $hiddenTypes
     */
    public function countUnread(User $recipient, array $hiddenTypes = []): int
    {
        $qb = $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('IDENTITY(n.recipient) = :recipient')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('recipient', $recipient->getId(), 'uuid');
        $this->hideTypes($qb, $hiddenTypes);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param list<string> $hiddenTypes
     *
     * @return list<UserNotification>
     */
    public function listForRecipient(User $recipient, ?bool $unreadOnly, int $offset, int $limit, array $hiddenTypes = []): array
    {
        $qb = $this->recipientQuery($recipient, $unreadOnly, $hiddenTypes);

        /** @var list<UserNotification> $rows */
        $rows = $qb
            ->orderBy('n.createdAt', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @param list<string> $hiddenTypes
     */
    public function countForRecipient(User $recipient, ?bool $unreadOnly, array $hiddenTypes = []): int
    {
        return (int) $this->recipientQuery($recipient, $unreadOnly, $hiddenTypes)
            ->select('COUNT(n.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function pruneReadBefore(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->delete(UserNotification::class, 'n')
            ->andWhere('n.readAt IS NOT NULL')
            ->andWhere('n.readAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->execute();
    }

    public function countReadBefore(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.readAt IS NOT NULL')
            ->andWhere('n.readAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function markAllRead(User $recipient, \DateTimeImmutable $at): int
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->update(UserNotification::class, 'n')
            ->set('n.readAt', ':at')
            ->andWhere('IDENTITY(n.recipient) = :recipient')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('at', $at)
            ->setParameter('recipient', $recipient->getId(), 'uuid')
            ->getQuery()
            ->execute();
    }

    /**
     * @return array{
     *     total: int,
     *     read: int,
     *     unread: int,
     *     by_type: array<string, array{total: int, read: int, unread: int}>
     * }
     */
    public function adminCounts(): array
    {
        /** @var list<array{type: NotificationType|string, total: string|int, read_count: string|int}> $rows */
        $rows = $this->createQueryBuilder('n')
            ->select('n.type AS type')
            ->addSelect('COUNT(n.id) AS total')
            ->addSelect('SUM(CASE WHEN n.readAt IS NOT NULL THEN 1 ELSE 0 END) AS read_count')
            ->groupBy('n.type')
            ->getQuery()
            ->getArrayResult();

        $result = ['total' => 0, 'read' => 0, 'unread' => 0, 'by_type' => []];
        foreach (NotificationType::cases() as $type) {
            $result['by_type'][$type->value] = ['total' => 0, 'read' => 0, 'unread' => 0];
        }
        foreach ($rows as $row) {
            $type = $row['type'] instanceof NotificationType ? $row['type']->value : (string) $row['type'];
            if (!isset($result['by_type'][$type])) {
                continue;
            }
            $total = (int) $row['total'];
            $read = (int) $row['read_count'];
            $result['by_type'][$type] = ['total' => $total, 'read' => $read, 'unread' => $total - $read];
            $result['total'] += $total;
            $result['read'] += $read;
        }
        $result['unread'] = $result['total'] - $result['read'];

        return $result;
    }

    /**
     * @return list<UserNotification>
     */
    public function adminList(
        ?NotificationType $type,
        ?bool $readStatus,
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $to,
        int $offset,
        int $limit,
    ): array {
        /** @var list<UserNotification> $rows */
        $rows = $this->adminQuery($type, $readStatus, $from, $to)
            ->orderBy('n.createdAt', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function adminCount(
        ?NotificationType $type,
        ?bool $readStatus,
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $to,
    ): int {
        return (int) $this->adminQuery($type, $readStatus, $from, $to)
            ->select('COUNT(n.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param list<string> $hiddenTypes
     */
    private function recipientQuery(User $recipient, ?bool $unreadOnly, array $hiddenTypes = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('n')
            ->andWhere('IDENTITY(n.recipient) = :recipient')
            ->setParameter('recipient', $recipient->getId(), 'uuid');
        if (true === $unreadOnly) {
            $qb->andWhere('n.readAt IS NULL');
        }
        $this->hideTypes($qb, $hiddenTypes);

        return $qb;
    }

    /**
     * @param list<string> $hiddenTypes
     */
    private function hideTypes(QueryBuilder $qb, array $hiddenTypes): void
    {
        if ([] === $hiddenTypes) {
            return;
        }
        $enums = [];
        foreach ($hiddenTypes as $value) {
            $type = NotificationType::tryFrom($value);
            if ($type instanceof NotificationType) {
                $enums[] = $type;
            }
        }
        if ([] === $enums) {
            return;
        }
        $qb->andWhere('n.type NOT IN (:hiddenTypes)')
            ->setParameter('hiddenTypes', $enums);
    }

    private function adminQuery(
        ?NotificationType $type,
        ?bool $readStatus,
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $to,
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('n');
        if (null !== $type) {
            $qb->andWhere('n.type = :type')->setParameter('type', $type->value);
        }
        if (null !== $readStatus) {
            $qb->andWhere(true === $readStatus ? 'n.readAt IS NOT NULL' : 'n.readAt IS NULL');
        }
        if (null !== $from) {
            $qb->andWhere('n.createdAt >= :from')->setParameter('from', $from);
        }
        if (null !== $to) {
            $qb->andWhere('n.createdAt < :to')->setParameter('to', $to);
        }

        return $qb;
    }
}
