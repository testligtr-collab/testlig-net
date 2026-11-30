<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaPublicPublicationMutationResult;
use App\Dto\SecurityAuditContext;
use App\Entity\QnaAnswer;
use App\Entity\QnaPublicPublication;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaPublicPublicationStatus;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\QnaException;
use App\Repository\QnaAnswerRepository;
use App\Repository\QnaPublicPublicationRepository;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only public Q&A showcase lifecycle manager.
 *
 * Locking discipline:
 * - Always reloads actor with PESSIMISTIC_READ and checks active+verified SuperAdmin.
 * - Always locks QnaQuestion BEFORE QnaPublicPublication (PESSIMISTIC_WRITE + HINT_REFRESH)
 *   matching QnaModerationManager to prevent hide-vs-publish races and deadlocks.
 * - Keeps URL slug immutable once created, enforces expectedVersion / expectedStatus, and
 *   records ID/status-only audit metadata without editorial or private text.
 */
final class QnaPublicPublicationManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FreshUserLoader $freshUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly QnaAnswerRepository $answers,
        private readonly QnaPublicPublicationRepository $publications,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.admin_qna_publication_write')]
        private readonly RateLimiterFactory $writeLimiter,
    ) {
    }

    public function createDraft(
        Uuid $actorId,
        Uuid $questionId,
        string $rawTitle,
        string $rawQuestionText,
        string $rawAnswerText,
    ): QnaPublicPublicationMutationResult {
        $this->consumeRateLimit($actorId);

        try {
            [$title, $questionText, $answerText] = $this->validateEditorialFields($rawTitle, $rawQuestionText, $rawAnswerText);
        } catch (\InvalidArgumentException $exception) {
            throw QnaException::invalidPublicationInput($exception->getMessage());
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $questionId,
                $title,
                $questionText,
                $answerText,
            ): QnaPublicPublicationMutationResult|QnaException {
                $freshActor = $this->freshSuperAdmin($actorId);
                if (null === $freshActor) {
                    return QnaException::unauthorized();
                }

                $question = $this->lockQuestion($questionId);
                if (!$question instanceof QnaQuestion) {
                    return QnaException::notFound();
                }

                $sourceError = $this->assertQuestionEligible($question);
                if ($sourceError instanceof QnaException) {
                    return $sourceError;
                }

                $existing = $this->lockPublicationByQuestion($questionId);
                if ($existing instanceof QnaPublicPublication) {
                    return QnaException::publicationAlreadyExists();
                }

                $slug = $this->uniqueSlug(QnaText::slug($title, 'soru'), $questionId);
                $now = UtcInstant::ensure($this->clock->now());

                $publication = QnaPublicPublication::createDraft(
                    $question,
                    $freshActor,
                    $slug,
                    $title,
                    $questionText,
                    $answerText,
                    $now,
                );
                $this->entityManager->persist($publication);
                $this->entityManager->flush();

                $this->recordAudit(
                    SecurityAuditAction::QnaPublicPublicationCreated,
                    $freshActor,
                    $publication,
                    $question,
                    [
                        'status' => $publication->getStatus()->value,
                        'version' => $publication->getVersion(),
                    ],
                );
                $this->entityManager->flush();

                return new QnaPublicPublicationMutationResult(true, $publication);
            });
        } catch (UniqueConstraintViolationException) {
            if ($this->publications->findOneByQuestionId($questionId) instanceof QnaPublicPublication) {
                throw QnaException::publicationAlreadyExists();
            }

            throw QnaException::publicationConflict();
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::publicationConflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        return $result;
    }

    public function updateEditorial(
        Uuid $actorId,
        Uuid $publicationId,
        string $rawTitle,
        string $rawQuestionText,
        string $rawAnswerText,
        ?int $expectedVersion = null,
        ?QnaPublicPublicationStatus $expectedStatus = null,
    ): QnaPublicPublicationMutationResult {
        $this->consumeRateLimit($actorId);

        try {
            [$title, $questionText, $answerText] = $this->validateEditorialFields($rawTitle, $rawQuestionText, $rawAnswerText);
        } catch (\InvalidArgumentException $exception) {
            throw QnaException::invalidPublicationInput($exception->getMessage());
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $publicationId,
                $title,
                $questionText,
                $answerText,
                $expectedVersion,
                $expectedStatus,
            ): QnaPublicPublicationMutationResult|QnaException {
                $freshActor = $this->freshSuperAdmin($actorId);
                if (null === $freshActor) {
                    return QnaException::unauthorized();
                }

                $locked = $this->lockQuestionAndPublication($publicationId);
                if (null === $locked) {
                    return QnaException::publicationNotFound();
                }
                [$question, $publication] = $locked;

                if (null !== $expectedVersion && $publication->getVersion() !== $expectedVersion) {
                    return QnaException::publicationConflict();
                }
                if (null !== $expectedStatus && $publication->getStatus() !== $expectedStatus) {
                    return QnaException::publicationConflict();
                }

                $now = UtcInstant::ensure($this->clock->now());
                $publication->updateEditorial($freshActor, $title, $questionText, $answerText, $now);
                $this->entityManager->flush();

                $this->recordAudit(
                    SecurityAuditAction::QnaPublicPublicationUpdated,
                    $freshActor,
                    $publication,
                    $question,
                    [
                        'status' => $publication->getStatus()->value,
                        'version' => $publication->getVersion(),
                    ],
                );
                $this->entityManager->flush();

                return new QnaPublicPublicationMutationResult(true, $publication);
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::publicationConflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        return $result;
    }

    public function publish(
        Uuid $actorId,
        Uuid $publicationId,
        ?int $expectedVersion = null,
        ?QnaPublicPublicationStatus $expectedStatus = null,
    ): QnaPublicPublicationMutationResult {
        $this->consumeRateLimit($actorId);

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $publicationId,
                $expectedVersion,
                $expectedStatus,
            ): QnaPublicPublicationMutationResult|QnaException {
                $freshActor = $this->freshSuperAdmin($actorId);
                if (null === $freshActor) {
                    return QnaException::unauthorized();
                }

                $locked = $this->lockQuestionAndPublication($publicationId);
                if (null === $locked) {
                    return QnaException::publicationNotFound();
                }
                [$question, $publication] = $locked;

                if (null !== $expectedVersion && $publication->getVersion() !== $expectedVersion) {
                    return QnaException::publicationConflict();
                }
                if (null !== $expectedStatus && $publication->getStatus() !== $expectedStatus) {
                    return QnaException::publicationConflict();
                }

                $oldStatus = $publication->getStatus();
                if (!$oldStatus->canPublish()) {
                    return QnaException::invalidPublicationTransition();
                }

                // Re-verify source eligibility and editorial fields inside the transaction before publishing.
                $sourceError = $this->assertQuestionEligible($question);
                if ($sourceError instanceof QnaException) {
                    return $sourceError;
                }

                try {
                    $this->validateEditorialFields(
                        $publication->getPublicTitle(),
                        $publication->getPublicQuestionText(),
                        $publication->getPublicAnswerText(),
                    );
                } catch (\InvalidArgumentException $exception) {
                    return QnaException::invalidPublicationInput($exception->getMessage());
                }

                $now = UtcInstant::ensure($this->clock->now());
                $publication->publish($freshActor, $now);
                $this->entityManager->flush();

                $this->recordAudit(
                    SecurityAuditAction::QnaPublicPublicationPublished,
                    $freshActor,
                    $publication,
                    $question,
                    [
                        'old_status' => $oldStatus->value,
                        'status' => $publication->getStatus()->value,
                        'version' => $publication->getVersion(),
                    ],
                );
                $this->entityManager->flush();

                return new QnaPublicPublicationMutationResult(true, $publication);
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::publicationConflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        return $result;
    }

    public function unpublish(
        Uuid $actorId,
        Uuid $publicationId,
        ?int $expectedVersion = null,
        ?QnaPublicPublicationStatus $expectedStatus = null,
    ): QnaPublicPublicationMutationResult {
        $this->consumeRateLimit($actorId);

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $publicationId,
                $expectedVersion,
                $expectedStatus,
            ): QnaPublicPublicationMutationResult|QnaException {
                $freshActor = $this->freshSuperAdmin($actorId);
                if (null === $freshActor) {
                    return QnaException::unauthorized();
                }

                $locked = $this->lockQuestionAndPublication($publicationId);
                if (null === $locked) {
                    return QnaException::publicationNotFound();
                }
                [$question, $publication] = $locked;

                if (null !== $expectedVersion && $publication->getVersion() !== $expectedVersion) {
                    return QnaException::publicationConflict();
                }
                if (null !== $expectedStatus && $publication->getStatus() !== $expectedStatus) {
                    return QnaException::publicationConflict();
                }

                $oldStatus = $publication->getStatus();
                if (!$oldStatus->canUnpublish()) {
                    return QnaException::invalidPublicationTransition();
                }

                $now = UtcInstant::ensure($this->clock->now());
                $publication->unpublish($freshActor, $now);
                $this->entityManager->flush();

                $this->recordAudit(
                    SecurityAuditAction::QnaPublicPublicationUnpublished,
                    $freshActor,
                    $publication,
                    $question,
                    [
                        'old_status' => $oldStatus->value,
                        'status' => $publication->getStatus()->value,
                        'reason_code' => 'admin_unpublished',
                        'version' => $publication->getVersion(),
                    ],
                );
                $this->entityManager->flush();

                return new QnaPublicPublicationMutationResult(true, $publication);
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::publicationConflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        return $result;
    }

    private function consumeRateLimit(Uuid $actorId): void
    {
        if (!$this->writeLimiter->create($actorId->toRfc4122())->consume()->isAccepted()) {
            throw QnaException::rateLimited();
        }
    }

    private function freshSuperAdmin(Uuid $actorId): ?User
    {
        $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
        if (!$actor instanceof User || !$this->adminAuthorization->canManageQnaPublications($actor)) {
            return null;
        }

        return $actor;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function validateEditorialFields(string $rawTitle, string $rawQuestionText, string $rawAnswerText): array
    {
        return [
            QnaText::publicTitle($rawTitle),
            QnaText::publicQuestion($rawQuestionText),
            QnaText::publicAnswer($rawAnswerText),
        ];
    }

    private function assertQuestionEligible(QnaQuestion $question): ?QnaException
    {
        if (QnaQuestionScope::Platform !== $question->getScope()) {
            return QnaException::sourceNotEligible('Yalnız platform kapsamındaki sorular vitrine alınabilir.');
        }
        if (QnaQuestionVisibility::Visible !== $question->getVisibility()) {
            return QnaException::sourceNotEligible('Moderasyonla gizlenen sorular vitrine alınamaz veya yayımlanamaz.');
        }
        if (QnaQuestionStatus::Answered !== $question->getStatus()) {
            return QnaException::sourceNotEligible('Yalnız uzman tarafından yanıtlanmış sorular vitrine alınabilir.');
        }
        $answer = $this->answers->findOneByQuestion($question);
        if (!$answer instanceof QnaAnswer) {
            return QnaException::sourceNotEligible('Kaynak sorunun uzman yanıtı bulunamadı.');
        }

        return null;
    }

    /**
     * Always acquires locks in deterministic order: QnaQuestion first, then QnaPublicPublication.
     *
     * @return array{0: QnaQuestion, 1: QnaPublicPublication}|null
     */
    private function lockQuestionAndPublication(Uuid $publicationId): ?array
    {
        $rawQuestionId = $this->entityManager->createQueryBuilder()
            ->select('q.id AS qid')
            ->from(QnaPublicPublication::class, 'p')
            ->innerJoin('p.question', 'q')
            ->andWhere('p.id = :id')
            ->setParameter('id', $publicationId, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        $questionIdValue = \is_array($rawQuestionId) ? ($rawQuestionId['qid'] ?? null) : null;
        $questionUuid = match (true) {
            $questionIdValue instanceof Uuid => $questionIdValue,
            \is_string($questionIdValue) && Uuid::isValid($questionIdValue) => Uuid::fromString($questionIdValue),
            \is_string($questionIdValue) && 16 === \strlen($questionIdValue) => Uuid::fromBinary($questionIdValue),
            default => null,
        };
        if (null === $questionUuid) {
            return null;
        }

        $question = $this->lockQuestion($questionUuid);
        $publication = $this->lockPublication($publicationId);
        if (!$question instanceof QnaQuestion || !$publication instanceof QnaPublicPublication) {
            return null;
        }

        return [$question, $publication];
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

    private function lockPublication(Uuid $publicationId): ?QnaPublicPublication
    {
        $publication = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(QnaPublicPublication::class, 'p')
            ->andWhere('p.id = :id')
            ->setParameter('id', $publicationId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $publication instanceof QnaPublicPublication ? $publication : null;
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

    private function uniqueSlug(string $base, Uuid $questionId): string
    {
        $slug = $base;
        $suffix = 2;
        while ($this->publications->slugExists($slug)) {
            if ($suffix > 50) {
                $short = substr(str_replace('-', '', $questionId->toRfc4122()), -8);

                return mb_substr($base, 0, 70, 'UTF-8').'-'.$short;
            }
            $slug = mb_substr($base, 0, 70, 'UTF-8').'-'.$suffix;
            ++$suffix;
        }

        return $slug;
    }

    /**
     * @param array<string, int|string> $extra
     */
    private function recordAudit(
        SecurityAuditAction $action,
        User $actor,
        QnaPublicPublication $publication,
        QnaQuestion $question,
        array $extra,
    ): void {
        $pubIdStr = $publication->getId()->toRfc4122();
        $metadata = array_merge([
            'resource_type' => 'qna_public_publication',
            'resource_id' => $pubIdStr,
            'qna_public_publication_id' => $pubIdStr,
            'qna_question_id' => $question->getId()->toRfc4122(),
            'canonical_subject_id' => $question->getCanonicalSubject()->getId()->toRfc4122(),
            'catalog_topic_id' => $question->getCatalogTopic()->getId()->toRfc4122(),
            'grade_level' => $question->getGradeLevel()->value,
        ], $extra);

        $this->auditRecorder->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: $metadata,
            correlationId: Uuid::v7()->toRfc4122(),
            captureRequestHashes: false,
        ), false);
    }
}
