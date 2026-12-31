<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Service\ActiveVerifiedUserPolicy;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * "Rol olarak gez": only an active, verified Super Admin may switch, and only into a demo account.
 * Used as the firewall's switch_user role (subject = the target user).
 *
 * @extends Voter<string, User>
 */
final class RolePreviewVoter extends Voter
{
    public const SWITCH = 'CAN_ROLE_PREVIEW';

    public function __construct(private readonly ActiveVerifiedUserPolicy $policy)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::SWITCH === $attribute && $subject instanceof User;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if ($token instanceof SwitchUserToken) {
            return false; // no nested switching
        }
        $actor = $token->getUser();

        return $actor instanceof User
            && $subject->isDemo()
            && !$actor->isDemo()
            && $this->policy->isActiveVerifiedSuperAdmin($actor);
    }
}
