<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\SecurityAuditContext;
use App\Entity\QnaAnswer;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\QnaException;
use App\Repository\QnaAnswerRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\FreshUserLoader;
use App\Service\Notification\QnaNotificationFanout;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * Atomic single-answer recording for platform Q&A questions.
 *
 * Uses PESSIMISTIC_WRITE on QnaQuestion plus database UNIQUE(question_id) on qna_answers
 * so concurrent submissions or double submits never create a second answer or overwrite the first.
 */
final class QnaAnswerManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly QnaExpertScopeResolverInterface $scopeResolver,
        private readonly QnaAnswerRepository $answers,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.qna_answer_record')]
        private readonly RateLimiterFactory $answerLimiter,
        private readonly QnaNotificationFanout $notificationFanout,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function recordAnswer(User $actor, Uuid $questionId, string $rawAnswerText): QnaAnswer
    {
        $limit = $this->answerLimiter->create($actor->getId()->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw QnaException::rateLimited();
        }

        $actorId = $actor->getId();

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $questionId,
                $rawAnswerText,
            ): QnaAnswer|QnaException {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->activeUsers->isActiveAndVerified($freshActor)) {
                    return QnaException::unauthorized();
                }

                $scope = $this->scopeResolver->resolve($freshActor);
                if (!$scope->hasAuthorizedSubjects()) {
                    return QnaException::unauthorized();
                }

                $question = $this->lockQuestion($questionId);
                if (!$question instanceof QnaQuestion) {
                    return QnaException::notFound();
                }

                if (QnaQuestionVisibility::Visible !== $question->getVisibility()) {
                    return QnaException::questionHidden();
                }

                if (!$this->scopeResolver->canAccessQuestion($freshActor, $question)) {
                    return QnaException::unauthorized();
                }

                if (QnaQuestionStatus::Pending !== $question->getStatus()
                    || null !== $this->answers->findOneByQuestion($question)
                ) {
                    return QnaException::alreadyAnswered();
                }

                try {
                    $answerText = QnaText::answer($rawAnswerText);
                } catch (\InvalidArgumentException $exception) {
                    return QnaException::invalidAnswerText($exception->getMessage());
                }

                $now = UtcInstant::ensure($this->clock->now());
                $question->markAnswered($now);
                $answer = QnaAnswer::record($question, $freshActor, $answerText, $now);
                $this->entityManager->persist($answer);
                $this->entityManager->flush();

                $questionIdStr = $question->getId()->toRfc4122();
                $answerIdStr = $answer->getId()->toRfc4122();
                $this->auditRecorder->record(new SecurityAuditContext(
                    action: SecurityAuditAction::QnaAnswerRecorded,
                    actorType: SecurityAuditActorType::User,
                    outcome: SecurityAuditOutcome::Success,
                    actorUser: $freshActor,
                    metadata: [
                        'resource_type' => 'qna_answer',
                        'resource_id' => $answerIdStr,
                        'qna_question_id' => $questionIdStr,
                        'qna_answer_id' => $answerIdStr,
                        'canonical_subject_id' => $question->getCanonicalSubject()->getId()->toRfc4122(),
                        'catalog_topic_id' => $question->getCatalogTopic()->getId()->toRfc4122(),
                        'grade_level' => $question->getGradeLevel()->value,
                        'qna_scope' => $question->getScope()->value,
                        'status' => $question->getStatus()->value,
                    ],
                    correlationId: Uuid::v7()->toRfc4122(),
                ));

                return $answer;
            });
        } catch (UniqueConstraintViolationException) {
            throw QnaException::alreadyAnswered();
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::conflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        try {
            $this->notificationFanout->afterAnswer($result);
        } catch (\Throwable $exception) {
            $this->logger->error('Q&A answer notification fan-out failed.', [
                'answer_id' => $result->getId()->toRfc4122(),
                'exception' => $exception,
            ]);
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
}
