<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaExpertAssignmentResult;
use App\Dto\SecurityAuditContext;
use App\Entity\QnaExpertSubjectActiveGuard;
use App\Entity\QnaExpertSubjectAssignment;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\QnaExpertSubjectAssignmentStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SubjectStatus;
use App\Enum\UserRole;
use App\Exception\QnaException;
use App\Repository\QnaExpertSubjectActiveGuardRepository;
use App\Repository\QnaExpertSubjectAssignmentRepository;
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
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only management of platform Q&A expert–subject assignments.
 *
 * Enforces:
 * - active + verified ROLE_SUPER_ADMIN actor (server-side under PESSIMISTIC_READ),
 * - active + verified ROLE_EXPERT_TEACHER target user,
 * - active canonical platform Subject (never institution ClassroomCourse or self-profile),
 * - at most one active assignment per (expert, canonical_subject) via active-guard PK,
 * - non-destructive revocation that preserves historical Q&A questions and answers.
 */
final class QnaExpertAssignmentManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly QnaExpertSubjectAssignmentRepository $assignments,
        private readonly QnaExpertSubjectActiveGuardRepository $activeGuards,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.admin_qna_expert_assign')]
        private readonly RateLimiterFactory $assignLimiter,
        #[Autowire(service: 'limiter.admin_qna_expert_revoke')]
        private readonly RateLimiterFactory $revokeLimiter,
    ) {
    }

    public function assign(Uuid $actorId, Uuid $expertUserId, Uuid $subjectId): QnaExpertAssignmentResult
    {
        $limit = $this->assignLimiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw QnaException::rateLimited();
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $expertUserId,
                $subjectId,
            ): QnaExpertAssignmentResult|QnaException {
                $users = $this->freshUsers->findFreshLockedUsers([$actorId, $expertUserId], LockMode::PESSIMISTIC_READ);
                $freshActor = $users[$actorId->toRfc4122()] ?? null;
                if (!$freshActor instanceof User || !$this->adminAuthorization->canManageQnaExpertAssignments($freshActor)) {
                    return QnaException::unauthorized();
                }

                $freshExpert = $users[$expertUserId->toRfc4122()] ?? null;
                if (!$freshExpert instanceof User) {
                    return QnaException::invalidAssignment('Seçilen uzman öğretmen hesabı bulunamadı.');
                }
                if (!$this->activeUsers->isActiveAndVerified($freshExpert)) {
                    return QnaException::invalidAssignment('Yalnız aktif ve e-postası doğrulanmış uzman öğretmenler atanabilir.');
                }
                if (!\in_array(UserRole::ExpertTeacher->value, $freshExpert->getRoles(), true)) {
                    return QnaException::invalidAssignment('Seçilen kullanıcıda uzman öğretmen rolü bulunmuyor.');
                }

                $lockedSubject = $this->findLockedSubject($subjectId);
                if (!$lockedSubject instanceof Subject) {
                    return QnaException::invalidAssignment('Seçilen platform dersi bulunamadı.');
                }
                if (SubjectStatus::Active !== $lockedSubject->getStatus()) {
                    return QnaException::invalidAssignment('Yalnız aktif platform dersleri uzman kapsamına atanabilir.');
                }

                $existingGuard = $this->activeGuards->findFor($freshExpert->getId(), $lockedSubject->getId());
                if ($existingGuard instanceof QnaExpertSubjectActiveGuard) {
                    $existing = $existingGuard->getAssignment();
                    $this->entityManager->refresh($existing);
                    if (QnaExpertSubjectAssignmentStatus::Active === $existing->getStatus()) {
                        return new QnaExpertAssignmentResult(false, $existing);
                    }
                }

                $now = UtcInstant::ensure($this->clock->now());
                $assignment = QnaExpertSubjectAssignment::assign(
                    $freshExpert,
                    $lockedSubject,
                    $freshActor,
                    $now,
                );
                $this->assignments->save($assignment, false);
                $this->activeGuards->save(
                    QnaExpertSubjectActiveGuard::bind($freshExpert, $lockedSubject, $assignment),
                    false,
                );

                $assignmentIdStr = $assignment->getId()->toRfc4122();
                $this->auditRecorder->record(new SecurityAuditContext(
                    action: SecurityAuditAction::QnaExpertSubjectAssigned,
                    actorType: SecurityAuditActorType::User,
                    outcome: SecurityAuditOutcome::Success,
                    actorUser: $freshActor,
                    subjectUser: $freshExpert,
                    metadata: [
                        'resource_type' => 'qna_expert_subject_assignment',
                        'resource_id' => $assignmentIdStr,
                        'qna_expert_assignment_id' => $assignmentIdStr,
                        'canonical_subject_id' => $lockedSubject->getId()->toRfc4122(),
                        'status' => $assignment->getStatus()->value,
                    ],
                    correlationId: Uuid::v7()->toRfc4122(),
                    captureRequestHashes: false,
                ), false);

                $this->entityManager->flush();

                return new QnaExpertAssignmentResult(true, $assignment);
            });
        } catch (UniqueConstraintViolationException) {
            throw QnaException::alreadyAssigned();
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::conflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        return $result;
    }

    public function revoke(Uuid $actorId, Uuid $assignmentId): bool
    {
        $limit = $this->revokeLimiter->create($actorId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw QnaException::rateLimited();
        }

        try {
            $result = $this->entityManager->wrapInTransaction(function () use (
                $actorId,
                $assignmentId,
            ): bool|QnaException {
                $freshActor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
                if (!$freshActor instanceof User || !$this->adminAuthorization->canManageQnaExpertAssignments($freshActor)) {
                    return QnaException::unauthorized();
                }

                $assignment = $this->findLockedAssignment($assignmentId);
                if (!$assignment instanceof QnaExpertSubjectAssignment) {
                    return QnaException::assignmentNotFound();
                }

                if (QnaExpertSubjectAssignmentStatus::Active !== $assignment->getStatus()) {
                    return false;
                }

                $oldStatus = $assignment->getStatus()->value;
                $now = UtcInstant::ensure($this->clock->now());
                $assignment->revoke($freshActor, $now);

                $guard = $this->activeGuards->findFor(
                    $assignment->getExpert()->getId(),
                    $assignment->getCanonicalSubject()->getId(),
                );
                if ($guard instanceof QnaExpertSubjectActiveGuard
                    && $guard->getAssignment()->getId()->equals($assignment->getId())
                ) {
                    $this->activeGuards->remove($guard, false);
                }

                $assignmentIdStr = $assignment->getId()->toRfc4122();
                $this->auditRecorder->record(new SecurityAuditContext(
                    action: SecurityAuditAction::QnaExpertSubjectRevoked,
                    actorType: SecurityAuditActorType::User,
                    outcome: SecurityAuditOutcome::Success,
                    actorUser: $freshActor,
                    subjectUser: $assignment->getExpert(),
                    metadata: [
                        'resource_type' => 'qna_expert_subject_assignment',
                        'resource_id' => $assignmentIdStr,
                        'qna_expert_assignment_id' => $assignmentIdStr,
                        'canonical_subject_id' => $assignment->getCanonicalSubject()->getId()->toRfc4122(),
                        'old_status' => $oldStatus,
                        'status' => $assignment->getStatus()->value,
                    ],
                    correlationId: Uuid::v7()->toRfc4122(),
                    captureRequestHashes: false,
                ), false);

                $this->entityManager->flush();

                return true;
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw QnaException::conflict();
        }

        if ($result instanceof QnaException) {
            throw $result;
        }

        return $result;
    }

    private function findLockedSubject(Uuid $subjectId): ?Subject
    {
        $subject = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(Subject::class, 's')
            ->andWhere('s.id = :id')
            ->setParameter('id', $subjectId, 'uuid')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->getOneOrNullResult();

        return $subject instanceof Subject ? $subject : null;
    }

    private function findLockedAssignment(Uuid $assignmentId): ?QnaExpertSubjectAssignment
    {
        $assignment = $this->entityManager->createQueryBuilder()
            ->select('a', 'exp', 'sub')
            ->from(QnaExpertSubjectAssignment::class, 'a')
            ->innerJoin('a.expert', 'exp')
            ->innerJoin('a.canonicalSubject', 'sub')
            ->andWhere('a.id = :id')
            ->setParameter('id', $assignmentId, 'uuid')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $assignment instanceof QnaExpertSubjectAssignment ? $assignment : null;
    }
}
