<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaExpertScopeDecision;
use App\Entity\QnaExpertSubjectAssignment;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaExpertSubjectAssignmentStatus;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionVisibility;
use App\Enum\SubjectStatus;
use App\Enum\UserRole;
use App\Service\ActiveVerifiedUserPolicy;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/**
 * Resolves expert Q&A scope from admin-approved platform Subject assignments.
 *
 * Fail-closed guarantees:
 * - Active + verified user holding ROLE_EXPERT_TEACHER only.
 * - Never trusts self-edited TeacherProfessionalProfile or institution CourseTeacherAssignment.
 * - Excludes revoked assignments and inactive/archived canonical Subjects.
 * - Inside an active DB transaction (e.g. QnaAnswerManager::recordAnswer), uses
 *   LockMode::PESSIMISTIC_READ (current read) so concurrent revocation under MariaDB
 *   REPEATABLE READ cannot leave stale authorization visible to an answer write.
 */
final class DoctrineQnaExpertScopeResolver implements QnaExpertScopeResolverInterface
{
    private const MISSING_SCOPE_REASON = 'Hesabınıza atanmış etkin bir platform dersi kapsamı bulunmuyor. Yönetim tarafından ders ataması yapılana kadar kuyruk boş kalır ve sorulara erişilemez.';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
    ) {
    }

    public function resolve(User $actor): QnaExpertScopeDecision
    {
        if (!$this->activeUsers->isActiveAndVerified($actor)) {
            return QnaExpertScopeDecision::denied();
        }
        if (!\in_array(UserRole::ExpertTeacher->value, $actor->getRoles(), true)) {
            return QnaExpertScopeDecision::denied();
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('a', 'sub')
            ->from(QnaExpertSubjectAssignment::class, 'a')
            ->innerJoin('a.canonicalSubject', 'sub')
            ->andWhere('a.expert = :expert')
            ->andWhere('a.status = :activeStatus')
            ->andWhere('sub.status = :subjectActive')
            ->setParameter('expert', $actor->getId(), 'uuid')
            ->setParameter('activeStatus', QnaExpertSubjectAssignmentStatus::Active)
            ->setParameter('subjectActive', SubjectStatus::Active)
            ->orderBy('a.assignedAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true);

        if ($this->entityManager->getConnection()->isTransactionActive()) {
            $query->setLockMode(LockMode::PESSIMISTIC_READ);
        }

        /** @var list<QnaExpertSubjectAssignment> $assignments */
        $assignments = $query->getResult();
        if ([] === $assignments) {
            return QnaExpertScopeDecision::unscoped(self::MISSING_SCOPE_REASON);
        }

        $subjectIds = [];
        foreach ($assignments as $assignment) {
            $subject = $assignment->getCanonicalSubject();
            $subjectIds[$subject->getId()->toRfc4122()] = $subject->getId();
        }

        return QnaExpertScopeDecision::allowSubjects(array_values($subjectIds));
    }

    public function canAccessQuestion(User $actor, QnaQuestion $question): bool
    {
        if (QnaQuestionScope::Platform !== $question->getScope()) {
            return false;
        }
        if (QnaQuestionVisibility::Visible !== $question->getVisibility()) {
            return false;
        }
        $decision = $this->resolve($actor);
        if (!$decision->hasAuthorizedSubjects()) {
            return false;
        }

        $subjectId = $question->getCanonicalSubject()->getId();
        foreach ($decision->subjectIds as $allowed) {
            if ($allowed->equals($subjectId)) {
                return true;
            }
        }

        return false;
    }
}
