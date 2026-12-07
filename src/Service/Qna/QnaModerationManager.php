<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaModerationResult;
use App\Dto\SecurityAuditContext;
use App\Entity\QnaPublicPublication;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaPublicPublicationStatus;
use App\Enum\QnaQuestionVisibility;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\QnaException;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only Q&A moderation (hide / unhide).
 *
 * Guarantees:
 * - Active + verified ROLE_SUPER_ADMIN checked under PESSIMISTIC_READ.
 * - Question locked with PESSIMISTIC_WRITE + HINT_REFRESH so hide/unhide and expert answers
 *   serialize cleanly in MariaDB without deleting answers or assignments.
 * - Optional expectedVersion / expectedVisibility prevents stale forms from overwriting newer decisions.
 * - Repeated identical transitions return changed=false without emitting duplicate success audits.
 * - Audit metadata contains identifiers/statuses only (never moderation reason, question text, or answer text).
 */
final class QnaModerationManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FreshUserLoader $freshUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.admin_qna_moderation_hide')]
        private readonly RateLimiterFactory $hideLimiter,
        #[Autowire(service: 'limiter.admin_qna_moderation_unhide')]
        private readonly RateLimiterFactory $unhideLimiter,
    ) {
    }

    public function hide(
        Uuid $actorId,
        Uuid $questionId,
        string $rawReason,
        ?int $expectedVersion = null,
        ?QnaQuestionVisibility $expectedVisibility = null,
    ): QnaModerationResult {
        return $this->transition(
            actorId: $actorId,
            questionId: $questionId,
            rawReason: $rawReason,
            targetVisibility: QnaQuestionVisibility::Hidden,
            auditAction: SecurityAuditAction::QnaQuestionHidden,
            limiter: $this->hideLimiter,
            expectedVersion: $expectedVersion,
            expectedVisibility: $expectedVisibility,
        );
    }

    public function unhide(
        Uuid $actorId,
        Uuid $questionId,
        string $rawReason,
        ?int $expectedVersion = null,
        ?QnaQuestionVisibility $expectedVisibility = null,
    ): QnaModerationResult {
        return $this->transition(
            actorId: $actorId,
            questionId: $questionId,
            rawReason: $rawReason,
            targetVisibility: QnaQuestionVisibility::Visible,
            auditAction: SecurityAuditAction::QnaQuestionUnhidden,
            limiter: $this->unhideLimiter,
            expectedVersion: $expectedVersion,
            expectedVisibility: $expectedVisibility,
        );
    }

    private function transition(
        Uuid $actorId,
        Uuid $questionId,
        string $rawReason,
        QnaQuestionVisibility $targetVisibility,
        SecurityAuditAction $auditAction,
        RateLimiterFactory $limiter,
        ?int $expectedVersion,
        ?QnaQuestionVisibility $expectedVisibility,
    ): QnaModerationResult {
        $limit = $limiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw QnaException::rateLimited();
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $questionId,
                $rawReason,
                $targetVisibility,
                $auditAction,
                $expectedVersion,
                $expectedVisibility,
            ): QnaModerationResult|QnaException {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->adminAuthorization->canManageQnaModeration($freshActor)) {
                    return QnaException::unauthorized();
                }

                $question = $this->lockQuestion($questionId);
                if (!$question instanceof QnaQuestion) {
                    return QnaException::notFound();
                }

                if (null !== $expectedVersion && $question->getModerationVersion() !== $expectedVersion) {
                    return QnaException::moderationConflict();
                }
                if (null !== $expectedVisibility && $question->getVisibility() !== $expectedVisibility) {
                    return QnaException::moderationConflict();
                }

                try {
                    $reason = QnaText::moderationReason($rawReason);
                } catch (\InvalidArgumentException $exception) {
                    return QnaException::invalidModerationReason($exception->getMessage());
                }

                $oldVisibility = $question->getVisibility();
                if ($oldVisibility === $targetVisibility) {
                    return new QnaModerationResult(false, $question);
                }

                $now = UtcInstant::ensure($this->clock->now());
                $changed = QnaQuestionVisibility::Hidden === $targetVisibility
                    ? $question->hide($freshActor, $reason, $now)
                    : $question->unhide($freshActor, $reason, $now);

                if (!$changed) {
                    return new QnaModerationResult(false, $question);
                }

                // Hiding a source immediately withdraws any linked published showcase entry
                // inside the same transaction lock; unhiding never auto-republishes it.
                $withdrawnPublication = null;
                if (QnaQuestionVisibility::Hidden === $targetVisibility) {
                    $publication = $this->lockPublicationByQuestion($questionId);
                    if ($publication instanceof QnaPublicPublication && QnaPublicPublicationStatus::Published === $publication->getStatus()) {
                        $publication->unpublish($freshActor, $now);
                        $withdrawnPublication = $publication;
                    }
                }

                $this->entityManager->flush();

                $questionIdStr = $question->getId()->toRfc4122();
                $this->auditRecorder->record(new SecurityAuditContext(
                    action: $auditAction,
                    actorType: SecurityAuditActorType::User,
                    outcome: SecurityAuditOutcome::Success,
                    actorUser: $freshActor,
                    metadata: [
                        'resource_type' => 'qna_question',
                        'resource_id' => $questionIdStr,
                        'qna_question_id' => $questionIdStr,
                        'canonical_subject_id' => $question->getCanonicalSubject()->getId()->toRfc4122(),
                        'catalog_topic_id' => $question->getCatalogTopic()->getId()->toRfc4122(),
                        'grade_level' => $question->getGradeLevel()->value,
                        'qna_scope' => $question->getScope()->value,
                        'status' => $question->getStatus()->value,
                        'old_visibility' => $oldVisibility->value,
                        'visibility' => $question->getVisibility()->value,
                        'version' => $question->getModerationVersion(),
                    ],
                    correlationId: Uuid::v7()->toRfc4122(),
                    captureRequestHashes: false,
                ), false);

                if ($withdrawnPublication instanceof QnaPublicPublication) {
                    $pubIdStr = $withdrawnPublication->getId()->toRfc4122();
                    $this->auditRecorder->record(new SecurityAuditContext(
                        action: SecurityAuditAction::QnaPublicPublicationUnpublished,
                        actorType: SecurityAuditActorType::User,
                        outcome: SecurityAuditOutcome::Success,
                        actorUser: $freshActor,
                        metadata: [
                            'resource_type' => 'qna_public_publication',
                            'resource_id' => $pubIdStr,
                            'qna_public_publication_id' => $pubIdStr,
                            'qna_question_id' => $questionIdStr,
                            'canonical_subject_id' => $question->getCanonicalSubject()->getId()->toRfc4122(),
                            'catalog_topic_id' => $question->getCatalogTopic()->getId()->toRfc4122(),
                            'grade_level' => $question->getGradeLevel()->value,
                            'old_status' => QnaPublicPublicationStatus::Published->value,
                            'status' => $withdrawnPublication->getStatus()->value,
                            'reason_code' => 'source_hidden',
                            'version' => $withdrawnPublication->getVersion(),
                        ],
                        correlationId: Uuid::v7()->toRfc4122(),
                        captureRequestHashes: false,
                    ), false);
                }

                $this->entityManager->flush();

                return new QnaModerationResult(true, $question);
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::conflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        return $result;
    }

    private function lockQuestion(Uuid $questionId): ?QnaQuestion
    {
        $question = $this->entityManager->createQueryBuilder()
            ->select('q')
            ->from(QnaQuestion::class, 'q')
            ->andWhere('q.id = :id')
            ->setParameter('id', $questionId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $question instanceof QnaQuestion ? $question : null;
    }

    private function lockPublicationByQuestion(Uuid $questionId): ?QnaPublicPublication
    {
        $publication = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(QnaPublicPublication::class, 'p')
            ->andWhere('IDENTITY(p.question) = :qid')
            ->setParameter('qid', $questionId, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $publication instanceof QnaPublicPublication ? $publication : null;
    }
}
