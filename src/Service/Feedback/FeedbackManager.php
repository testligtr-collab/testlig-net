<?php

declare(strict_types=1);

namespace App\Service\Feedback;

use App\Dto\FeedbackCreateResult;
use App\Dto\SecurityAuditContext;
use App\Entity\FeedbackSubmission;
use App\Entity\User;
use App\Enum\FeedbackStatus;
use App\Enum\FeedbackType;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\FeedbackException;
use App\Repository\FeedbackSubmissionRepository;
use App\Security\AdminAuthorization;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * Transactional feedback creation (owner) and SuperAdmin moderation: new → reviewed,
 * new|reviewed → spam, spam → status before spam.
 *
 * Feedback lives in feedback_submissions, separate from support tickets, so moderation never changes
 * ticket counts or filters. Create is idempotent per form token via UNIQUE(owner_id, request_token).
 * A transition locks the row with PESSIMISTIC_WRITE and requires the expected version and status;
 * a request whose target state is already in place succeeds without a second write or audit row.
 *
 * Audit metadata carries only resource type, id, and status; subject, body, and owner details never leave the table.
 */
final class FeedbackManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FeedbackSubmissionRepository $feedback,
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.feedback_create')]
        private readonly RateLimiterFactory $createLimiter,
        #[Autowire(service: 'limiter.feedback_moderate')]
        private readonly RateLimiterFactory $moderateLimiter,
    ) {
    }

    public function create(
        User $actor,
        string $requestToken,
        FeedbackType $type,
        string $rawSubject,
        string $rawBody,
    ): FeedbackCreateResult {
        if (!$this->activeUsers->isActiveAndVerified($actor)) {
            throw FeedbackException::unauthorized();
        }

        $requestToken = strtolower(trim($requestToken));
        if (!FeedbackText::isRequestToken($requestToken)) {
            throw FeedbackException::invalidForm();
        }

        $actorId = $actor->getId();
        $existing = $this->feedback->findIdByOwnerAndToken($actorId, $requestToken);
        if (null !== $existing) {
            return new FeedbackCreateResult($existing, false);
        }

        try {
            $subject = FeedbackText::subject($rawSubject);
        } catch (\InvalidArgumentException $exception) {
            throw FeedbackException::invalidSubject($exception->getMessage());
        }
        try {
            $body = FeedbackText::body($rawBody);
        } catch (\InvalidArgumentException $exception) {
            throw FeedbackException::invalidBody($exception->getMessage());
        }

        $limit = $this->createLimiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw FeedbackException::rateLimited();
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $requestToken,
                $type,
                $subject,
                $body,
            ): FeedbackSubmission|FeedbackException {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->activeUsers->isActiveAndVerified($freshActor)) {
                    return FeedbackException::unauthorized();
                }

                $feedback = FeedbackSubmission::open(
                    $freshActor,
                    $requestToken,
                    $type,
                    $subject,
                    $body,
                    UtcInstant::ensure($this->clock->now()),
                );
                $this->entityManager->persist($feedback);
                $this->entityManager->flush();

                $this->recordAudit(SecurityAuditAction::FeedbackCreated, $freshActor, $feedback);

                return $feedback;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = $this->feedback->findIdByOwnerAndToken($actorId, $requestToken);
            if (null === $existing) {
                throw FeedbackException::conflict();
            }

            return new FeedbackCreateResult($existing, false);
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw FeedbackException::conflict();
        }

        if ($result instanceof FeedbackException) {
            throw $result;
        }

        return new FeedbackCreateResult($result->getId(), true);
    }

    /**
     * Allowed pairs: new→reviewed, new→spam, reviewed→spam, spam→(status before spam, default reviewed).
     *
     * @return bool true when the state changed; false when the target state was already in place
     */
    public function transition(
        Uuid $actorId,
        Uuid $feedbackId,
        int $expectedVersion,
        FeedbackStatus $expectedStatus,
        FeedbackStatus $targetStatus,
    ): bool {
        if ($expectedVersion < 0 || !self::isAllowedPair($expectedStatus, $targetStatus)) {
            throw FeedbackException::invalidForm();
        }

        $limit = $this->moderateLimiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw FeedbackException::rateLimited();
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $feedbackId,
                $expectedVersion,
                $expectedStatus,
                $targetStatus,
            ): bool|FeedbackException {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->adminAuthorization->canViewPlannedAdminSections($freshActor)) {
                    return FeedbackException::unauthorized();
                }

                $feedback = $this->feedback->findForTransitionLocked($feedbackId);
                if (!$feedback instanceof FeedbackSubmission) {
                    return FeedbackException::notFound();
                }

                if ($feedback->getStatus() === $targetStatus) {
                    return false;
                }
                if ($feedback->getStatus() !== $expectedStatus || $feedback->getVersion() !== $expectedVersion) {
                    return FeedbackException::conflict();
                }

                $now = UtcInstant::ensure($this->clock->now());
                if (FeedbackStatus::Spam === $expectedStatus) {
                    if ($feedback->getRestoreStatus() !== $targetStatus) {
                        return FeedbackException::invalidForm();
                    }
                    $feedback->restoreFromSpam($freshActor, $now);
                    $action = SecurityAuditAction::FeedbackSpamRestored;
                } elseif (FeedbackStatus::Spam === $targetStatus) {
                    $feedback->markSpam($now);
                    $action = SecurityAuditAction::FeedbackMarkedSpam;
                } else {
                    $feedback->markReviewed($freshActor, $now);
                    $action = SecurityAuditAction::FeedbackReviewed;
                }

                $this->entityManager->flush();
                $this->recordAudit($action, $freshActor, $feedback);

                return true;
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw FeedbackException::conflict();
        }

        if ($result instanceof FeedbackException) {
            throw $result;
        }

        return $result;
    }

    public static function isAllowedPair(FeedbackStatus $from, FeedbackStatus $to): bool
    {
        return match ($from) {
            FeedbackStatus::New => FeedbackStatus::Reviewed === $to || FeedbackStatus::Spam === $to,
            FeedbackStatus::Reviewed => FeedbackStatus::Spam === $to,
            FeedbackStatus::Spam => FeedbackStatus::New === $to || FeedbackStatus::Reviewed === $to,
        };
    }

    private function recordAudit(SecurityAuditAction $action, User $actor, FeedbackSubmission $feedback): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'feedback',
                'resource_id' => $feedback->getId()->toRfc4122(),
                'status' => $feedback->getStatus()->value,
            ],
            correlationId: Uuid::v7()->toRfc4122(),
        ));
    }
}
