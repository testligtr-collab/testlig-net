<?php

declare(strict_types=1);

namespace App\Service\Support;

use App\Dto\SecurityAuditContext;
use App\Dto\SupportTicketCreateResult;
use App\Entity\SupportTicket;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SupportTicketStatus;
use App\Exception\SupportTicketException;
use App\Repository\SupportTicketRepository;
use App\Security\AdminAuthorization;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\FreshUserLoader;
use App\Service\Notification\SupportNotificationFanout;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * Transactional support ticket creation (owner) and single reply (SuperAdmin).
 *
 * Create is idempotent per form token: UNIQUE(owner_id, request_token) turns a double submit
 * or network retry into the already stored ticket. Reply locks the ticket row with
 * PESSIMISTIC_WRITE and requires status=awaiting plus the expected version, so a concurrent
 * or stale second reply fails without overwriting the first.
 *
 * Audit metadata carries only resource id and status; subject, body, and reply text never leave the table.
 */
final class SupportTicketManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SupportTicketRepository $tickets,
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.support_ticket_create')]
        private readonly RateLimiterFactory $createLimiter,
        #[Autowire(service: 'limiter.support_ticket_reply')]
        private readonly RateLimiterFactory $replyLimiter,
        private readonly SupportNotificationFanout $notificationFanout,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function create(User $actor, string $requestToken, string $rawSubject, string $rawBody): SupportTicketCreateResult
    {
        if (!$this->activeUsers->isActiveAndVerified($actor)) {
            throw SupportTicketException::unauthorized();
        }

        $requestToken = strtolower(trim($requestToken));
        if (!SupportTicketText::isRequestToken($requestToken)) {
            throw SupportTicketException::invalidForm();
        }

        $actorId = $actor->getId();
        $existing = $this->tickets->findIdByOwnerAndToken($actorId, $requestToken);
        if (null !== $existing) {
            return new SupportTicketCreateResult($existing, false);
        }

        try {
            $subject = SupportTicketText::subject($rawSubject);
        } catch (\InvalidArgumentException $exception) {
            throw SupportTicketException::invalidSubject($exception->getMessage());
        }
        try {
            $body = SupportTicketText::body($rawBody);
        } catch (\InvalidArgumentException $exception) {
            throw SupportTicketException::invalidBody($exception->getMessage());
        }

        $limit = $this->createLimiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw SupportTicketException::rateLimited();
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $requestToken,
                $subject,
                $body,
            ): SupportTicket|SupportTicketException {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->activeUsers->isActiveAndVerified($freshActor)) {
                    return SupportTicketException::unauthorized();
                }

                $ticket = SupportTicket::open(
                    $freshActor,
                    $requestToken,
                    $subject,
                    $body,
                    UtcInstant::ensure($this->clock->now()),
                );
                $this->entityManager->persist($ticket);
                $this->entityManager->flush();

                $this->recordAudit(SecurityAuditAction::SupportTicketCreated, $freshActor, $ticket);

                return $ticket;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = $this->tickets->findIdByOwnerAndToken($actorId, $requestToken);
            if (null === $existing) {
                throw SupportTicketException::conflict();
            }

            return new SupportTicketCreateResult($existing, false);
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw SupportTicketException::conflict();
        }

        if ($result instanceof SupportTicketException) {
            throw $result;
        }

        return new SupportTicketCreateResult($result->getId(), true);
    }

    public function reply(
        Uuid $actorId,
        Uuid $ticketId,
        int $expectedVersion,
        SupportTicketStatus $expectedStatus,
        string $rawReply,
    ): SupportTicket {
        if ($expectedVersion < 0 || SupportTicketStatus::Awaiting !== $expectedStatus) {
            throw SupportTicketException::invalidForm();
        }

        $limit = $this->replyLimiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw SupportTicketException::rateLimited();
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $ticketId,
                $expectedVersion,
                $rawReply,
            ): SupportTicket|SupportTicketException {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                    return SupportTicketException::unauthorized();
                }

                $ticket = $this->tickets->findForReplyLocked($ticketId);
                if (!$ticket instanceof SupportTicket) {
                    return SupportTicketException::notFound();
                }

                if (SupportTicketStatus::Awaiting !== $ticket->getStatus() || null !== $ticket->getReplyBody()) {
                    return SupportTicketException::alreadyReplied();
                }
                if ($ticket->getVersion() !== $expectedVersion) {
                    return SupportTicketException::conflict();
                }

                try {
                    $replyBody = SupportTicketText::reply($rawReply);
                } catch (\InvalidArgumentException $exception) {
                    return SupportTicketException::invalidReply($exception->getMessage());
                }

                $ticket->recordReply($freshActor, $replyBody, UtcInstant::ensure($this->clock->now()));
                $this->entityManager->flush();

                $this->recordAudit(SecurityAuditAction::SupportTicketReplied, $freshActor, $ticket);

                return $ticket;
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw SupportTicketException::conflict();
        }

        if ($result instanceof SupportTicketException) {
            throw $result;
        }

        try {
            $this->notificationFanout->afterReply($result);
        } catch (\Throwable $exception) {
            $this->logger->error('Support reply notification fan-out failed.', [
                'ticket_id' => $result->getId()->toRfc4122(),
                'exception' => $exception,
            ]);
        }

        return $result;
    }

    private function recordAudit(SecurityAuditAction $action, User $actor, SupportTicket $ticket): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'support_ticket',
                'resource_id' => $ticket->getId()->toRfc4122(),
                'status' => $ticket->getStatus()->value,
            ],
            correlationId: Uuid::v7()->toRfc4122(),
        ));
    }
}
