<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaExpertScopeDecision;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaQuestionScope;
use App\Enum\UserRole;
use App\Service\ActiveVerifiedUserPolicy;

/**
 * Fail-closed expert Q&A scope resolver against the current domain model.
 *
 * The current codebase models ROLE_EXPERT_TEACHER as a global role flag without
 * an admin-assigned or verified per-subject/per-institution expert scope binding
 * (TeacherProfessionalProfile is self-editable at /ogretmen/profil without approval,
 * UserModulePermission only covers ROLE_MODERATOR without subject grants, and
 * CourseTeacherAssignment only binds institution classroom teachers).
 *
 * Until a server-controlled expert-subject assignment model exists, this resolver
 * returns an empty authorized scope so ROLE_EXPERT_TEACHER never leaks across subjects.
 */
final class DoctrineQnaExpertScopeResolver implements QnaExpertScopeResolverInterface
{
    private const MISSING_SCOPE_REASON = 'Uzman öğretmen rolü için sistemde yönetim tarafından doğrulanmış ders veya konu kapsamı ataması henüz tanımlı değil. Güvenlik gereği genel rol tüm derslere erişim vermez.';

    public function __construct(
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

        return QnaExpertScopeDecision::unscoped(self::MISSING_SCOPE_REASON);
    }

    public function canAccessQuestion(User $actor, QnaQuestion $question): bool
    {
        if (QnaQuestionScope::Platform !== $question->getScope()) {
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
