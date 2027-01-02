<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\SecurityAuditContext;
use App\Entity\RoleSectionSetting;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StaffSection;
use App\Repository\RoleSectionSettingRepository;
use App\Security\RoleSectionPolicy;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Rol bölümleri ayarını kaydeder ve denetim kaydına yazar. Yalnız Süper Yönetici çağırır.
 */
final class RoleSectionSettingsManager
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RoleSectionSettingRepository $settings,
        private readonly RoleSectionPolicy $policy,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{role: string, label: string}>
     */
    public function roles(): array
    {
        return array_map(static fn ($r): array => ['role' => $r->value, 'label' => StaffSection::staffRoleLabel($r)], StaffSection::staffRoles());
    }

    /**
     * @return list<array{key: string, label: string, description: string, soon: bool, states: array<string, bool>}>
     */
    public function matrix(): array
    {
        $rows = [];
        foreach (StaffSection::cases() as $section) {
            $states = [];
            foreach (StaffSection::staffRoles() as $role) {
                $states[$role->value] = $this->policy->isOpenForRole($role, $section);
            }
            $rows[] = ['key' => $section->value, 'label' => $section->label(), 'description' => $section->description(), 'soon' => !$section->hasStaffScreen(), 'states' => $states];
        }

        return $rows;
    }

    /**
     * @param array<mixed> $enabled formdan gelen "rol|bölüm" anahtarları (işaretli olanlar)
     *
     * @return int değişen kayıt sayısı
     */
    public function save(User $actor, array $enabled): int
    {
        $wanted = [];
        foreach ($enabled as $key) {
            if (\is_string($key)) {
                $wanted[$key] = true;
            }
        }
        $now = $this->clock->now();
        $changes = [];
        foreach (StaffSection::cases() as $section) {
            foreach (StaffSection::staffRoles() as $role) {
                $key = $role->value.'|'.$section->value;
                $open = isset($wanted[$key]);
                if ($open === $this->policy->isOpenForRole($role, $section)) {
                    continue;
                }
                $row = $this->settings->find(['role' => $role->value, 'section' => $section->value]);
                if ($row instanceof RoleSectionSetting) {
                    $row->change($open, $actor, $now);
                } else {
                    $this->em->persist(new RoleSectionSetting($role->value, $section->value, $open, $actor, $now));
                }
                $changes[] = ['role' => $role->value, 'section' => $section->value, 'enabled' => $open];
            }
        }

        return $this->commit($actor, $changes, 'save');
    }

    public function resetToDefault(User $actor): int
    {
        $changes = [];
        foreach ($this->settings->findAll() as $row) {
            if (!$row->isEnabled()) {
                $changes[] = ['role' => $row->getRole(), 'section' => $row->getSection(), 'enabled' => true];
            }
            $this->em->remove($row);
        }

        return $this->commit($actor, $changes, 'reset');
    }

    /**
     * @param list<array{role: string, section: string, enabled: bool}> $changes
     */
    private function commit(User $actor, array $changes, string $mode): int
    {
        if ([] === $changes && 'save' === $mode) {
            return 0;
        }
        $this->em->flush();
        $this->policy->reset();
        if ([] !== $changes) {
            $this->auditRecorder->record(new SecurityAuditContext(
                action: SecurityAuditAction::RoleSectionsChanged,
                actorType: SecurityAuditActorType::User,
                outcome: SecurityAuditOutcome::Success,
                actorUser: $actor,
                metadata: [
                    'source' => 'role_sections_'.$mode,
                    'added_permissions' => array_values(array_map(static fn (array $c): string => $c['role'].'|'.$c['section'], array_filter($changes, static fn (array $c): bool => $c['enabled']))),
                    'removed_permissions' => array_values(array_map(static fn (array $c): string => $c['role'].'|'.$c['section'], array_filter($changes, static fn (array $c): bool => !$c['enabled']))),
                ],
            ));
        }

        return \count($changes);
    }
}
