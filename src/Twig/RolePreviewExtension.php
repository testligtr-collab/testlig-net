<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\RolePreview\DemoAccountProvisioner;
use App\RolePreview\RolePreviewRole;
use App\Service\StudentProfileManager;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Data for the "Rol olarak gez" bar shown at the top of every page while previewing.
 */
final class RolePreviewExtension extends AbstractExtension
{
    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly DemoAccountProvisioner $demos,
        private readonly StudentProfileManager $profiles,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('role_preview', $this->current(...))];
    }

    /**
     * @return array{label: string, student: bool, grade: ?int, grades: list<int>}|null
     */
    public function current(): ?array
    {
        $token = $this->tokens->getToken();
        $user = $token instanceof SwitchUserToken ? $token->getUser() : null;
        $role = $user instanceof User && $user->isDemo() ? RolePreviewRole::forUser($user) : null;
        if (null === $role) {
            return null;
        }
        $student = RolePreviewRole::Student === $role;
        $grades = [];
        if ($student) {
            foreach (\App\Enum\GradeLevel::cases() as $g) {
                if ($this->profiles->isGradeSelectable($g)) {
                    $grades[] = $g->value;
                }
            }
        }

        return [
            'label' => $role->label(),
            'student' => $student,
            'grade' => $student ? $this->demos->studentGrade()?->value : null,
            'grades' => $grades,
        ];
    }
}
