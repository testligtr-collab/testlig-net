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
        if ($user instanceof User) {
            $outcome = $this->institutionWorkspace->resolve($user)->outcome;
            if (\in_array($outcome, [InstitutionWorkspaceGate::PANEL, InstitutionWorkspaceGate::CHOOSE], true)) {
                return 'institution/layout.html.twig';
            }
        }

        if ($this->security->isGranted('ROLE_TEACHER')) {
            return 'teacher/layout.html.twig';
        }

        return $publicFallback;
    }
}
