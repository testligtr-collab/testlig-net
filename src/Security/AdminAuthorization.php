<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Enum\CurriculumOperation;
use App\Enum\ModeratorModuleGrant;
use App\Enum\StaffSection;
use App\Enum\UserRole;
use App\Exception\CommerceException;
use App\Service\ActiveVerifiedUserPolicy;

/**
 * Authorization for the Stage 2.20 admin / SuperAdmin operations panel.
 *
 * Callers must pass a freshly loaded User (FreshUserLoader + PESSIMISTIC_READ).
 * Holding ROLE_* on a stale in-memory User never bypasses these gates.
 */
final class AdminAuthorization
{
    public function __construct(
        private readonly ActiveVerifiedUserPolicy $activeVerifiedUserPolicy,
        private readonly CommerceAuthorization $commerceAuthorization,
        private readonly UserModulePermissionPolicy $modulePermissions,
        private readonly RoleSectionPolicy $sections,
        private readonly CurriculumActorPolicy $curriculumActors,
    ) {
    }

    /**
     * Active+verified ADMIN or SUPER_ADMIN may enter the admin shell.
     */
    public function assertCanAccessAdminShell(User $actor): void
    {
        $this->assertActiveVerifiedAdminOrSuperAdmin($actor);
    }

    /**
     * Same gate as shell access; ADMIN sees limited system content in the read-model.
     */
    public function assertCanViewSystemSummary(User $actor): void
    {
        $this->assertCanAccessAdminShell($actor);
    }

    /**
     * Payment / webhook / reconciliation operations: SUPER_ADMIN only.
     */
    public function assertCanOperatePayments(User $actor): void
    {
        $this->commerceAuthorization->assertCanOperatePayments($actor);
    }

    /**
     * Commerce catalog read (packages, offers, orders, subscriptions, licenses): ADMIN or SUPER_ADMIN.
     */
    public function assertCanViewCommerce(User $actor): void
    {
        $this->assertCanAccessAdminShell($actor);
    }

    /**
     * Security audit listing: SUPER_ADMIN only.
     *
     * ADMIN is denied because audit metadata may include operational identifiers
     * (provider codes, inbox event ids, reason codes) beyond general admin scope.
     */
    public function assertCanViewSecurityAudit(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->activeVerifiedUserPolicy->isSuperAdmin($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    /**
     * Dead-letter requeue: same bar as payment operations (SUPER_ADMIN).
     */
    public function assertCanRequeueDeadLetter(User $actor): void
    {
        $this->assertCanOperatePayments($actor);
    }

    /**
     * User list/detail: active+verified ADMIN or SUPER_ADMIN.
     */
    public function assertCanViewUsers(User $actor): void
    {
        $this->assertCanAccessAdminShell($actor);
    }

    /**
     * User role/status mutations: same shell gate; domain managers re-assert.
     */
    public function assertCanManageUsers(User $actor): void
    {
        $this->assertCanAccessAdminShell($actor);
    }

    /**
     * Institution list/detail: active+verified ADMIN or SUPER_ADMIN.
     */
    public function assertCanViewInstitutions(User $actor): void
    {
        $this->assertCanAccessAdminShell($actor);
    }

    /**
     * Institution create / status: SUPER_ADMIN only (matches InstitutionCreator/StatusManager).
     */
    public function assertCanCreateInstitutions(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->activeVerifiedUserPolicy->isSuperAdmin($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    public function assertCanManageInstitutions(User $actor): void
    {
        $this->assertCanCreateInstitutions($actor);
    }

    public function assertCanViewBranches(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->activeVerifiedUserPolicy->isSuperAdmin($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    public function assertCanViewAcademicYears(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->activeVerifiedUserPolicy->isSuperAdmin($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    public function assertCanViewClassrooms(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->activeVerifiedUserPolicy->isSuperAdmin($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    /**
     * Membership list/manage: SUPER_ADMIN only (domain allows SA or institution owner/manager;
     * admin panel does not expose institution-scoped owner tools here).
     */
    public function assertCanViewMemberships(User $actor): void
    {
        $this->assertCanCreateInstitutions($actor);
    }

    public function assertCanManageMemberships(User $actor): void
    {
        $this->assertCanCreateInstitutions($actor);
    }

    /**
     * Course catalog admin: active+verified ADMIN or SUPER_ADMIN.
     */
    public function assertCanViewCatalog(User $actor): void
    {
        $this->assertCanAccessAdminShell($actor);
    }

    public function assertCanManageCatalog(User $actor): void
    {
        $this->assertCanAccessAdminShell($actor);
    }

    /**
     * Canonical Subject mapping on CatalogSubject: SA | Admin | Head | Expert.
     */
    public function assertCanMapCatalogCanonical(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->hasAnyRole($actor, [
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::HeadTeacher,
            UserRole::ExpertTeacher,
        ])) {
            throw CommerceException::unauthorized();
        }
    }

    /**
     * Learning content workspace list/detail: SA | Admin | Head | Expert | Moderator | Teacher.
     */
    public function assertCanViewLearningContentWorkspace(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->hasAnyRole($actor, [
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::HeadTeacher,
            UserRole::ExpertTeacher,
            UserRole::Moderator,
            UserRole::Teacher,
        ])) {
            throw CommerceException::unauthorized();
        }
    }

    /**
     * Learning content create / policy mutations: SA | Admin | Head | Expert | Teacher.
     */
    public function assertCanManageLearningContentWorkspace(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->hasAnyRole($actor, [
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::HeadTeacher,
            UserRole::ExpertTeacher,
            UserRole::Teacher,
        ])) {
            throw CommerceException::unauthorized();
        }
    }

    public function canAccessAdminShell(User $actor): bool
    {
        return $this->isActiveVerifiedAdminOrSuperAdmin($actor);
    }

    public function canManageNews(User $actor): bool
    {
        return $this->canAccessAdminShell($actor);
    }

    public function canViewSystemSummary(User $actor): bool
    {
        return $this->canAccessAdminShell($actor);
    }

    public function canOperatePayments(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canViewCommerce(User $actor): bool
    {
        return $this->canAccessAdminShell($actor);
    }

    /**
     * Package and offer writes: active verified SUPER_ADMIN only.
     */
    public function canManageCommerceCatalog(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canViewPlannedAdminSections(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canManagePlatformSettings(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    /**
     * School list (Sistem → Okul listesi): active verified SUPER_ADMIN only.
     */
    public function canManageSchoolList(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canManageTigi(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor)
            || $this->modulePermissions->allows($actor, ModeratorModuleGrant::TigiManage)
            || $this->staffSectionOpen($actor, StaffSection::Tigi);
    }

    /**
     * M26 destek kuyruğu: SuperAdmin, or a moderator holding the support.manage grant.
     */
    public function canManageSupport(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor)
            || $this->modulePermissions->allows($actor, ModeratorModuleGrant::SupportManage)
            || $this->staffSectionOpen($actor, StaffSection::Support);
    }

    public function canManageQnaExpertAssignments(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canManageQnaModeration(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canManageQnaPublications(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function assertCanManageQnaModeration(User $actor): void
    {
        if (!$this->canManageQnaModeration($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    public function assertCanManageQnaPublications(User $actor): void
    {
        if (!$this->canManageQnaPublications($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    public function canAccessExpertQnaQueue(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && $this->hasAnyRole($actor, [UserRole::ExpertTeacher])
            && $this->sections->isOpenForRole(UserRole::ExpertTeacher, StaffSection::Qna);
    }

    public function assertCanAccessExpertQnaQueue(User $actor): void
    {
        if (!$this->canAccessExpertQnaQueue($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    public function canViewSecurityAudit(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canManageModulePermissions(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canRequeueDeadLetter(User $actor): bool
    {
        return $this->canOperatePayments($actor);
    }

    public function canViewUsers(User $actor): bool
    {
        return $this->canAccessAdminShell($actor);
    }

    public function canManageUsers(User $actor): bool
    {
        return $this->canAccessAdminShell($actor);
    }

    public function canViewInstitutions(User $actor): bool
    {
        return $this->canAccessAdminShell($actor);
    }

    public function canCreateInstitutions(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canManageInstitutions(User $actor): bool
    {
        return $this->canCreateInstitutions($actor);
    }

    public function canViewBranches(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canCreateBranches(User $actor): bool
    {
        return $this->canViewBranches($actor);
    }

    public function canManageBranches(User $actor): bool
    {
        return $this->canViewBranches($actor);
    }

    public function canViewAcademicYears(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canCreateAcademicYears(User $actor): bool
    {
        return $this->canViewAcademicYears($actor);
    }

    public function canManageAcademicYears(User $actor): bool
    {
        return $this->canViewAcademicYears($actor);
    }

    public function canViewClassrooms(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    public function canCreateClassrooms(User $actor): bool
    {
        return $this->canViewClassrooms($actor);
    }

    public function canManageClassrooms(User $actor): bool
    {
        return $this->canViewClassrooms($actor);
    }

    public function canViewMemberships(User $actor): bool
    {
        return $this->canCreateInstitutions($actor);
    }

    public function canManageMemberships(User $actor): bool
    {
        return $this->canCreateInstitutions($actor);
    }

    public function canViewCurriculum(User $actor): bool
    {
        return $this->curriculumActors->allows($actor, CurriculumOperation::View);
    }

    public function canManageCurriculum(User $actor): bool
    {
        return $this->curriculumActors->allows($actor, CurriculumOperation::Manage);
    }

    public function canPublishCurriculum(User $actor): bool
    {
        return $this->curriculumActors->allows($actor, CurriculumOperation::Publish);
    }

    public function canArchiveCurriculum(User $actor): bool
    {
        return $this->curriculumActors->allows($actor, CurriculumOperation::Archive);
    }

    public function canChangeCurriculumAvailability(User $actor): bool
    {
        return $this->curriculumActors->allows($actor, CurriculumOperation::Availability);
    }

    public function canViewCatalog(User $actor): bool
    {
        return $this->canAccessAdminShell($actor);
    }

    public function canManageCatalog(User $actor): bool
    {
        return $this->canAccessAdminShell($actor);
    }

    public function canMapCatalogCanonical(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && $this->hasAnyRole($actor, [
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::HeadTeacher,
                UserRole::ExpertTeacher,
            ]);
    }

    public function canViewLearningContentWorkspace(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && ($this->hasAnyRole($actor, [UserRole::SuperAdmin, UserRole::Admin, UserRole::Teacher])
                || $this->sections->allows($actor, StaffSection::Lessons));
    }

    public function canManageLearningContentWorkspace(User $actor): bool
    {
        return ($this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && ($this->hasAnyRole($actor, [UserRole::SuperAdmin, UserRole::Admin, UserRole::Teacher])
                || $this->sections->allows($actor, StaffSection::Lessons)))
            || $this->modulePermissions->allows($actor, ModeratorModuleGrant::LearningContentManage);
    }

    /**
     * Review and return match the learning-content voter. Plain Teacher is excluded.
     */
    public function canReviewLearningContent(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && $this->sections->allows($actor, StaffSection::Lessons);
    }

    /**
     * M07 editör paneli: people who review platform content (no plain teacher).
     */
    public function canViewReviewQueue(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && ($this->sections->allows($actor, StaffSection::Lessons)
                || $this->sections->allows($actor, StaffSection::Questions)
                || $this->sections->allows($actor, StaffSection::Tests));
    }

    /**
     * Testlig Soru havuzu ve platform testleri: yalnız Süper Yönetici, Yönetici, Baş Öğretmen,
     * Uzman Öğretmen ve Moderatör görür. Öğretmen kendi soru ve testlerini kişisel çalışma
     * alanında yönetir (proje sahibi kararı, 31.12.2026).
     */
    public function canViewQuestionBank(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && ($this->sections->allows($actor, StaffSection::Questions)
                // Kişiye özel izin, rol bölümü kapalıyken de geçerlidir.
                || $this->modulePermissions->allows($actor, ModeratorModuleGrant::QuestionManage));
    }

    public function canViewTestBank(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && ($this->sections->allows($actor, StaffSection::Tests)
                || $this->modulePermissions->allows($actor, ModeratorModuleGrant::AssessmentAuthor));
    }

    /** Kısıtlı yöneticiler (moderatör dahil) “Testler” bölümü açıkken test oluşturur. */
    public function canAuthorTests(User $actor): bool
    {
        return $this->canAuthorInSection($actor, StaffSection::Tests)
            || $this->modulePermissions->allows($actor, ModeratorModuleGrant::AssessmentAuthor);
    }

    /** Kısıtlı yöneticiler (moderatör dahil) “Soru havuzu” bölümü açıkken soru yazar. */
    public function canAuthorQuestions(User $actor): bool
    {
        return $this->canAuthorInSection($actor, StaffSection::Questions)
            || $this->modulePermissions->allows($actor, ModeratorModuleGrant::QuestionManage);
    }

    /** Raporlar (Türkiye geneli rapor): Süper Yönetici, Yönetici ve bölümü açık kısıtlı yöneticiler. */
    public function canViewStaffReports(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && $this->sections->allows($actor, StaffSection::Reports);
    }

    public function canManageRoleSections(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveVerifiedSuperAdmin($actor);
    }

    private function staffSectionOpen(User $actor, StaffSection $section): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && $this->sections->isStaff($actor)
            && $this->sections->allows($actor, $section);
    }

    /**
     * Öğretmen kendi kişisel içeriğini her zaman yazar; Süper Yönetici ve Yönetici de.
     * Kısıtlı yöneticiler (moderatör, baş/uzman öğretmen) yalnız ilgili bölüm açıkken yazar.
     */
    private function canAuthorInSection(User $actor, StaffSection $section): bool
    {
        if (!$this->canAuthorByExistingRole($actor)) {
            return false;
        }
        if ($this->hasAnyRole($actor, [UserRole::SuperAdmin, UserRole::Admin, UserRole::Teacher])) {
            return true;
        }

        return $this->sections->allows($actor, $section);
    }

    private function canAuthorByExistingRole(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && $this->hasAnyRole($actor, [
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::HeadTeacher,
                UserRole::ExpertTeacher,
                UserRole::Moderator,
                UserRole::Teacher,
            ]);
    }

    private function assertActiveVerifiedAdminOrSuperAdmin(User $actor): void
    {
        $this->assertActiveVerified($actor);
        if (!$this->isAdminOrSuperAdmin($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    private function assertActiveVerified(User $actor): void
    {
        if (!$this->activeVerifiedUserPolicy->isActiveAndVerified($actor)) {
            throw CommerceException::unauthorized();
        }
    }

    private function isActiveVerifiedAdminOrSuperAdmin(User $actor): bool
    {
        return $this->activeVerifiedUserPolicy->isActiveAndVerified($actor)
            && $this->isAdminOrSuperAdmin($actor);
    }

    private function isAdminOrSuperAdmin(User $actor): bool
    {
        return $this->hasAnyRole($actor, [UserRole::Admin, UserRole::SuperAdmin]);
    }

    /**
     * @param list<UserRole> $roles
     */
    private function hasAnyRole(User $actor, array $roles): bool
    {
        $held = $actor->getRoles();
        foreach ($roles as $role) {
            if (\in_array($role->value, $held, true)) {
                return true;
            }
        }

        return false;
    }
}
