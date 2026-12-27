<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\SecurityAuditContext;
use App\Entity\CatalogSubject;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Entity\QnaQuestion;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\CatalogPublicationStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SubjectStatus;
use App\Enum\UserRole;
use App\Exception\QnaException;
use App\Repository\QnaQuestionRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use App\Time\UtcInstant;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * Transactional creation of platform student Q&A questions with server-side topic verification.
 */
final class QnaQuestionManager
{
    public const DAILY_QUESTION_LIMIT = 30;
    private const DAY_ZONE = 'Europe/Istanbul';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly QnaStudentTopicResolver $topicResolver,
        private readonly QnaQuestionRepository $questions,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.qna_question_create')]
        private readonly RateLimiterFactory $createLimiter,
    ) {
    }

    public function create(
        User $actor,
        string $subjectSlug,
        string $unitSlug,
        string $topicSlug,
        string $rawQuestionText,
    ): QnaQuestion {
        $resolved = $this->topicResolver->resolveEligibleTopicForStudent($actor, $subjectSlug, $unitSlug, $topicSlug);
        if (null === $resolved) {
            if (!$this->activeUsers->isActiveAndVerified($actor) || !\in_array(UserRole::Student->value, $actor->getRoles(), true)) {
                throw QnaException::unauthorized();
            }
            throw QnaException::topicNotAccessible();
        }

        try {
            $questionText = QnaText::question($rawQuestionText);
        } catch (\InvalidArgumentException $exception) {
            throw QnaException::invalidQuestionText($exception->getMessage());
        }

        if ($this->questionsCreatedToday($actor->getId()) >= self::DAILY_QUESTION_LIMIT) {
            throw QnaException::dailyQuestionLimitReached();
        }

        $limit = $this->createLimiter->create($actor->getId()->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw QnaException::rateLimited();
        }

        $actorId = $actor->getId();
        $topicId = $resolved->catalogTopic->getId();
        $unitId = $resolved->catalogUnit->getId();
        $catalogSubjectId = $resolved->catalogSubject->getId();
        $canonicalSubjectId = $resolved->canonicalSubject->getId();
        $gradeLevel = $resolved->gradeLevel;
        $scope = $resolved->scope;

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $topicId,
                $unitId,
                $catalogSubjectId,
                $canonicalSubjectId,
                $gradeLevel,
                $scope,
                $questionText,
            ): QnaQuestion|QnaException {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_WRITE);
                if (!$freshActor instanceof User
                    || !$this->activeUsers->isActiveAndVerified($freshActor)
                    || !\in_array(UserRole::Student->value, $freshActor->getRoles(), true)
                ) {
                    return QnaException::unauthorized();
                }

                if ($this->questionsCreatedToday($freshActor->getId()) >= self::DAILY_QUESTION_LIMIT) {
                    return QnaException::dailyQuestionLimitReached();
                }

                $topic = $this->refreshEntity(CatalogTopic::class, $topicId);
                $unit = $this->refreshEntity(CatalogUnit::class, $unitId);
                $catalogSubject = $this->refreshEntity(CatalogSubject::class, $catalogSubjectId);
                $canonicalSubject = $this->refreshEntity(Subject::class, $canonicalSubjectId);
                if (!$topic instanceof CatalogTopic
                    || !$unit instanceof CatalogUnit
                    || !$catalogSubject instanceof CatalogSubject
                    || !$canonicalSubject instanceof Subject
                ) {
                    return QnaException::topicNotAccessible();
                }

                if (CatalogPublicationStatus::Published !== $topic->getStatus()
                    || CatalogPublicationStatus::Published !== $unit->getStatus()
                    || CatalogPublicationStatus::Published !== $catalogSubject->getStatus()
                    || SubjectStatus::Active !== $canonicalSubject->getStatus()
                    || $catalogSubject->getGradeLevel() !== $gradeLevel
                ) {
                    return QnaException::topicNotAccessible();
                }

                $now = UtcInstant::ensure($this->clock->now());
                $question = QnaQuestion::ask(
                    $freshActor,
                    $topic,
                    $unit,
                    $catalogSubject,
                    $canonicalSubject,
                    $gradeLevel,
                    $scope,
                    $questionText,
                    $now,
                );
                $this->entityManager->persist($question);
                $this->entityManager->flush();

                $questionIdStr = $question->getId()->toRfc4122();
                $this->auditRecorder->record(new SecurityAuditContext(
                    action: SecurityAuditAction::QnaQuestionCreated,
                    actorType: SecurityAuditActorType::User,
                    outcome: SecurityAuditOutcome::Success,
                    actorUser: $freshActor,
                    metadata: [
                        'resource_type' => 'qna_question',
                        'resource_id' => $questionIdStr,
                        'qna_question_id' => $questionIdStr,
                        'catalog_topic_id' => $topic->getId()->toRfc4122(),
                        'catalog_subject_id' => $catalogSubject->getId()->toRfc4122(),
                        'canonical_subject_id' => $canonicalSubject->getId()->toRfc4122(),
                        'grade_level' => $gradeLevel->value,
                        'qna_scope' => $scope->value,
                        'status' => $question->getStatus()->value,
                    ],
                    correlationId: Uuid::v7()->toRfc4122(),
                ));

                return $question;
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::conflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        return $result;
    }

    private function questionsCreatedToday(Uuid $studentId): int
    {
        $zone = new \DateTimeZone(self::DAY_ZONE);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $from = UtcInstant::ensure($now->setTime(0, 0));
        $to = UtcInstant::ensure($now->setTime(0, 0)->modify('+1 day'));

        return $this->questions->countCreatedByStudentBetween($studentId, $from, $to);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function refreshEntity(string $class, Uuid $id): ?object
    {
        $entity = $this->entityManager->find($class, $id);
        if (!$entity instanceof $class) {
            return null;
        }
        $this->entityManager->refresh($entity);

        return $entity;
    }
}
