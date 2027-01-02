<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Service\FreshUserLoader;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Menu / IsGranted gate for the admin operations panel.
 *
 * Reloads the actor via FreshUserLoader (PESSIMISTIC_READ) so stale session roles
 * cannot open payment/audit surfaces. Domain services still re-assert on every call.
 *
 * @extends Voter<string, null>
 */
final class AdminVoter extends Voter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FreshUserLoader $freshUsers,
        private readonly AdminAuthorization $adminAuthorization,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return null === $subject && \in_array($attribute, AdminPermission::all(), true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $tokenUser = $token->getUser();
        if (!$tokenUser instanceof User) {
            return false;
        }

        try {
            return $this->entityManager->wrapInTransaction(function () use ($tokenUser, $attribute): bool {
                $actor = $this->freshUsers->findFreshLockedUser($tokenUser->getId(), LockMode::PESSIMISTIC_READ);
                if (!$actor instanceof User) {
                    return false;
                }

                return match ($attribute) {
                    AdminPermission::ADMIN_SHELL_ACCESS => $this->adminAuthorization->canAccessAdminShell($actor),
                    AdminPermission::ADMIN_SYSTEM_VIEW => $this->adminAuthorization->canViewSystemSummary($actor),
                    AdminPermission::ADMIN_PAYMENT_OPS => $this->adminAuthorization->canOperatePayments($actor),
                    AdminPermission::ADMIN_COMMERCE_VIEW => $this->adminAuthorization->canViewCommerce($actor),
                    AdminPermission::ADMIN_COMMERCE_MANAGE => $this->adminAuthorization->canManageCommerceCatalog($actor),
                    AdminPermission::ADMIN_AUDIT_VIEW => $this->adminAuthorization->canViewSecurityAudit($actor),
                    AdminPermission::ADMIN_DEAD_LETTER_REQUEUE => $this->adminAuthorization->canRequeueDeadLetter($actor),
                    AdminPermission::ADMIN_USERS_VIEW => $this->adminAuthorization->canViewUsers($actor),
                    AdminPermission::ADMIN_USERS_MANAGE => $this->adminAuthorization->canManageUsers($actor),
                    AdminPermission::ADMIN_INSTITUTIONS_VIEW => $this->adminAuthorization->canViewInstitutions($actor),
                    AdminPermission::ADMIN_INSTITUTIONS_CREATE => $this->adminAuthorization->canCreateInstitutions($actor),
                    AdminPermission::ADMIN_INSTITUTIONS_MANAGE => $this->adminAuthorization->canManageInstitutions($actor),
                    AdminPermission::ADMIN_BRANCHES_VIEW => $this->adminAuthorization->canViewBranches($actor),
                    AdminPermission::ADMIN_BRANCHES_CREATE => $this->adminAuthorization->canCreateBranches($actor),
                    AdminPermission::ADMIN_BRANCHES_MANAGE => $this->adminAuthorization->canManageBranches($actor),
                    AdminPermission::ADMIN_ACADEMIC_YEARS_VIEW => $this->adminAuthorization->canViewAcademicYears($actor),
                    AdminPermission::ADMIN_ACADEMIC_YEARS_CREATE => $this->adminAuthorization->canCreateAcademicYears($actor),
                    AdminPermission::ADMIN_ACADEMIC_YEARS_MANAGE => $this->adminAuthorization->canManageAcademicYears($actor),
                    AdminPermission::ADMIN_CLASSROOMS_VIEW => $this->adminAuthorization->canViewClassrooms($actor),
                    AdminPermission::ADMIN_CLASSROOMS_CREATE => $this->adminAuthorization->canCreateClassrooms($actor),
                    AdminPermission::ADMIN_CLASSROOMS_MANAGE => $this->adminAuthorization->canManageClassrooms($actor),
                    AdminPermission::ADMIN_MEMBERSHIPS_VIEW => $this->adminAuthorization->canViewMemberships($actor),
                    AdminPermission::ADMIN_MEMBERSHIPS_MANAGE => $this->adminAuthorization->canManageMemberships($actor),
                    AdminPermission::ADMIN_CATALOG_VIEW => $this->adminAuthorization->canViewCatalog($actor),
                    AdminPermission::ADMIN_CATALOG_MANAGE => $this->adminAuthorization->canManageCatalog($actor),
                    AdminPermission::ADMIN_CATALOG_MAP_CANONICAL => $this->adminAuthorization->canMapCatalogCanonical($actor),
                    AdminPermission::ADMIN_CURRICULUM_VIEW => $this->adminAuthorization->canViewCurriculum($actor),
                    AdminPermission::ADMIN_CURRICULUM_MANAGE => $this->adminAuthorization->canManageCurriculum($actor),
                    AdminPermission::ADMIN_CURRICULUM_PUBLISH => $this->adminAuthorization->canPublishCurriculum($actor),
                    AdminPermission::ADMIN_CURRICULUM_AVAILABILITY => $this->adminAuthorization->canChangeCurriculumAvailability($actor),
                    AdminPermission::ADMIN_CURRICULUM_ARCHIVE => $this->adminAuthorization->canArchiveCurriculum($actor),
                    AdminPermission::ADMIN_LEARNING_CONTENT_VIEW => $this->adminAuthorization->canViewLearningContentWorkspace($actor),
                    AdminPermission::ADMIN_LEARNING_CONTENT_MANAGE => $this->adminAuthorization->canManageLearningContentWorkspace($actor),
                    AdminPermission::ADMIN_QUESTION_VIEW => $this->adminAuthorization->canViewQuestionBank($actor),
                    AdminPermission::ADMIN_TEST_VIEW => $this->adminAuthorization->canViewTestBank($actor),
                    AdminPermission::ADMIN_NEWS_MANAGE => $this->adminAuthorization->canManageNews($actor),
                    AdminPermission::ADMIN_SECTION_ENTRY => $this->adminAuthorization->canViewPlannedAdminSections($actor),
                    AdminPermission::ADMIN_QNA_EXPERT_ASSIGNMENTS_MANAGE => $this->adminAuthorization->canManageQnaExpertAssignments($actor),
                    AdminPermission::ADMIN_QNA_MODERATION_MANAGE => $this->adminAuthorization->canManageQnaModeration($actor),
                    AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE => $this->adminAuthorization->canManageQnaPublications($actor),
                    AdminPermission::ADMIN_MODULE_PERMISSIONS_MANAGE => $this->adminAuthorization->canManageModulePermissions($actor),
                    AdminPermission::ADMIN_ROLE_SECTIONS_MANAGE => $this->adminAuthorization->canManageRoleSections($actor),
                    AdminPermission::ADMIN_ROADMAP_VIEW => $this->adminAuthorization->canAccessAdminShell($actor),
                    AdminPermission::ADMIN_PLATFORM_SETTINGS_MANAGE => $this->adminAuthorization->canManagePlatformSettings($actor),
                    AdminPermission::ADMIN_SCHOOL_LIST_MANAGE => $this->adminAuthorization->canManageSchoolList($actor),
                    AdminPermission::ADMIN_TIGI_MANAGE => $this->adminAuthorization->canManageTigi($actor),
                    AdminPermission::ADMIN_REVIEW_QUEUE_VIEW => $this->adminAuthorization->canViewReviewQueue($actor),
                    AdminPermission::ADMIN_SUPPORT_MANAGE => $this->adminAuthorization->canManageSupport($actor),
                    default => false,
                };
            });
        } catch (\Throwable) {
            return false;
        }
    }
}
