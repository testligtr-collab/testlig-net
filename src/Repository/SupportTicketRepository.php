<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\SupportTicketPage;
use App\Entity\SupportTicket;
use App\Entity\User;
use App\Enum\SupportTicketStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<SupportTicket>
 */
class SupportTicketRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SupportTicket::class);
    }

    public function findFreshById(Uuid $id): ?SupportTicket
    {
        $ticket = $this->createQueryBuilder('t')
            ->andWhere('t.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $ticket instanceof SupportTicket ? $ticket : null;
    }

    public function findOwnedById(User $owner, Uuid $id): ?SupportTicket
    {
        $ticket = $this->createQueryBuilder('t')
            ->andWhere('t.id = :id')
            ->andWhere('IDENTITY(t.owner) = :owner')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('owner', $owner->getId(), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $ticket instanceof SupportTicket ? $ticket : null;
    }

    public function findForReplyLocked(Uuid $id): ?SupportTicket
    {
        $ticket = $this->createQueryBuilder('t')
            ->andWhere('t.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $ticket instanceof SupportTicket ? $ticket : null;
    }

    /**
     * Plain DBAL read so it stays usable after an ORM unique-violation rollback closed the EntityManager.
     */
    public function findIdByOwnerAndToken(Uuid $ownerId, string $requestToken): ?Uuid
    {
        $raw = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM support_tickets WHERE owner_id = :owner AND request_token = :token LIMIT 1',
            ['owner' => $ownerId->toBinary(), 'token' => $requestToken],
        );

        return \is_string($raw) && 16 === \strlen($raw) ? Uuid::fromBinary($raw) : null;
    }

    public function findIdByGuestToken(string $requestToken): ?Uuid
    {
        $raw = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM support_tickets WHERE guest_request_token = :token LIMIT 1',
            ['token' => $requestToken],
        );

        return \is_string($raw) && 16 === \strlen($raw) ? Uuid::fromBinary($raw) : null;
    }

    public function ownerPage(User $owner, int $requestedPage, int $pageSize): SupportTicketPage
    {
        $total = (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('IDENTITY(t.owner) = :owner')
            ->setParameter('owner', $owner->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();

        $qb = $this->createQueryBuilder('t')
            ->andWhere('IDENTITY(t.owner) = :owner')
            ->setParameter('owner', $owner->getId(), 'uuid');

        return $this->slice($qb, $total, $requestedPage, $pageSize);
    }

    public function adminPage(?SupportTicketStatus $statusFilter, int $requestedPage, int $pageSize, bool $spamOnly = false): SupportTicketPage
    {
        $countQb = $this->createQueryBuilder('t')->select('COUNT(t.id)');
        $qb = $this->createQueryBuilder('t');
        $countQb->andWhere('t.spam = :spam')->setParameter('spam', $spamOnly);
        $qb->andWhere('t.spam = :spam')->setParameter('spam', $spamOnly);
        if (null !== $statusFilter) {
            $countQb->andWhere('t.status = :status')->setParameter('status', $statusFilter->value);
            $qb->andWhere('t.status = :status')->setParameter('status', $statusFilter->value);
        }
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        return $this->slice($qb, $total, $requestedPage, $pageSize);
    }

    /**
     * @return list<\App\Entity\SupportTicketMessage>
     */
    public function messagesFor(SupportTicket $ticket): array
    {
        /** @var list<\App\Entity\SupportTicketMessage> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('m')
            ->from(\App\Entity\SupportTicketMessage::class, 'm')
            ->andWhere('m.ticket = :ticket')
            ->setParameter('ticket', $ticket->getId(), 'uuid')
            ->orderBy('m.createdAt', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->setMaxResults(200)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return array{awaiting: int, answered: int, closed: int, spam: int}
     */
    public function countByStatus(): array
    {
        /** @var list<array{status: mixed, total: mixed}> $rows */
        $rows = $this->createQueryBuilder('t')
            ->select('t.status AS status', 'COUNT(t.id) AS total')
            ->andWhere('t.spam = false')
            ->groupBy('t.status')
            ->getQuery()
            ->getArrayResult();

        $counts = ['awaiting' => 0, 'answered' => 0, 'closed' => 0, 'spam' => 0];
        foreach ($rows as $row) {
            $status = $row['status'] instanceof SupportTicketStatus
                ? $row['status']
                : SupportTicketStatus::tryFrom(\is_string($row['status']) ? $row['status'] : '');
            if (null !== $status) {
                $counts[$status->value] = (int) $row['total'];
            }
        }
        $counts['spam'] = (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.spam = true')
            ->getQuery()
            ->getSingleScalarResult();

        return $counts;
    }

    private function slice(QueryBuilder $qb, int $total, int $requestedPage, int $pageSize): SupportTicketPage
    {
        $pageSize = max(1, $pageSize);
        $lastPage = max(1, intdiv(max(0, $total - 1), $pageSize) + 1);
        $page = min($lastPage, max(1, $requestedPage));

        /** @var list<SupportTicket> $rows */
        $rows = $qb
            ->orderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return new SupportTicketPage($rows, $total, $page, $lastPage, $pageSize);
    }
}
