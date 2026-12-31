<?php

declare(strict_types=1);

namespace App\Service\Panel;

use App\Entity\User;
use App\Service\InstitutionWorkspaceGate;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Resolves which role shell wraps account, notification and support pages.
 * Institution leadership keeps the institution chrome even when the user also has ROLE_TEACHER.
 */
final class PanelShellLayout
{
    public function __construct(
        private readonly Security $security,
        private readonly InstitutionWorkspaceGate $institutionWorkspace,
        private readonly \App\Security\AdminAuthorization $adminAuthorization,
        private readonly \App\Service\Admin\AdminNavBuilder $adminNavBuilder,
    ) {
    }

    public function resolve(string $publicFallback): string
    {
        if ($this->security->isGranted('ROLE_STUDENT')) {
            return 'student/layout.html.twig';
        }
        if ($this->security->isGranted('ROLE_PARENT')) {
            return 'parent/layout.html.twig';
        }

        $user = $this->security->getUser();
        // Platform staff (admin shell) keep the management chrome on their own account pages.
        if ($user instanceof User && $this->adminAuthorization->canAccessAdminShell($user)) {
            return 'account/_admin_layout.html.twig';
        }
        if ($user instanceof User) {
            $outcome = $this->institutionWorkspace->resolve($user)->outcome;
            if (\in_array($outcome, [InstitutionWorkspaceGate::PANEL, InstitutionWorkspaceGate::CHOOSE], true)) {
                return 'institution/layout.html.twig';
            }
        }

        // Moderatör, baş ve uzman öğretmen de çalışma alanı kabuğunu kullanır; yoksa bildirim ve
        // destek sayfaları stilsiz açılır (rol önizleme denetimi, 31.12.2026).
        foreach (['ROLE_TEACHER', 'ROLE_MODERATOR', 'ROLE_HEAD_TEACHER', 'ROLE_EXPERT_TEACHER'] as $role) {
            if ($this->security->isGranted($role)) {
                return 'teacher/layout.html.twig';
            }
        }

        return $publicFallback;
    }

    /**
     * Admin sidebar/top bar data for the current user, or an empty shell when not platform staff.
     *
     * @return array<string, mixed>
     */
    public function adminChrome(): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$this->adminAuthorization->canAccessAdminShell($user)) {
            return [];
        }

        return $this->adminNavBuilder->build($user);
    }
}
