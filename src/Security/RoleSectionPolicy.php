<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Enum\StaffSection;
use App\Enum\UserRole;
use App\Repository\RoleSectionSettingRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Rol bölümleri: kısıtlı yönetici rollerinin (moderatör, baş ve uzman öğretmen) hangi bölümlerde
 * çalışacağı. Süper Yönetici ve Yönetici her zaman geçer; öğretmen ve diğer roller hiç geçmez.
 * Kayıt yoksa bölüm açıktır (proje sahibi kararı, 31.12.2026).
 */
final class RoleSectionPolicy implements ResetInterface
{
    /** @var array<string, bool>|null */
    private ?array $map = null;

    public function __construct(private readonly RoleSectionSettingRepository $settings)
    {
    }

    public function isOpenForRole(UserRole $role, StaffSection $section): bool
    {
        $this->map ??= $this->settings->stateMap();

        return $this->map[$role->value.'|'.$section->value] ?? true;
    }

    /**
     * Kullanıcının kısıtlı yönetici rollerinden en az birinde bölüm açık mı.
     * Süper Yönetici ve Yönetici için her zaman true; kısıtlı yönetici rolü yoksa false.
     */
    public function allows(User $user, StaffSection $section): bool
    {
        return $this->allowsRoles($user->getRoles(), $section);
    }

    /**
     * @param list<string> $roles
     */
    public function allowsRoles(array $roles, StaffSection $section): bool
    {
        if (\in_array(UserRole::SuperAdmin->value, $roles, true) || \in_array(UserRole::Admin->value, $roles, true)) {
            return true;
        }
        foreach (StaffSection::staffRoles() as $role) {
            if (\in_array($role->value, $roles, true) && $this->isOpenForRole($role, $section)) {
                return true;
            }
        }

        return false;
    }

    /** Kullanıcı kısıtlı yönetici rollerinden birine sahip mi (açık/kapalıya bakmadan). */
    public function isStaff(User $user): bool
    {
        foreach (StaffSection::staffRoles() as $role) {
            if (\in_array($role->value, $user->getRoles(), true)) {
                return true;
            }
        }

        return false;
    }

    public function reset(): void
    {
        $this->map = null;
    }
}
