<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Entity\User;
use App\Enum\TigiSection;
use App\Enum\UserRole;

/**
 * Maps the signed-in account to the single role section Tigi may load besides genel.
 */
final class TigiAudience
{
    public function sectionFor(?User $user): ?TigiSection
    {
        if (!$user instanceof User) {
            return null;
        }

        $roles = $user->getRoles();
        if ($this->hasAny($roles, [UserRole::SuperAdmin, UserRole::Admin, UserRole::Moderator])) {
            return TigiSection::Admin;
        }
        if ($this->hasAny($roles, [UserRole::InstitutionManager])) {
            return TigiSection::Kurum;
        }
        if ($this->hasAny($roles, [UserRole::Teacher, UserRole::ExpertTeacher, UserRole::HeadTeacher])) {
            return TigiSection::Ogretmen;
        }
        if ($this->hasAny($roles, [UserRole::Parent])) {
            return TigiSection::Veli;
        }
        if ($this->hasAny($roles, [UserRole::Student])) {
            return TigiSection::Ogrenci;
        }

        return null;
    }

    /**
     * @param list<string>   $roles
     * @param list<UserRole> $wanted
     */
    private function hasAny(array $roles, array $wanted): bool
    {
        foreach ($wanted as $role) {
            if (\in_array($role->value, $roles, true)) {
                return true;
            }
        }

        return false;
    }
}
