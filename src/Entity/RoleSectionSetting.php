<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RoleSectionSettingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Bir kısıtlı yönetici rolü için bir bölümün açık/kapalı kaydı. Kayıt yoksa bölüm açıktır.
 */
#[ORM\Entity(repositoryClass: RoleSectionSettingRepository::class)]
#[ORM\Table(name: 'role_section_settings')]
class RoleSectionSetting
{
    #[ORM\Id]
    #[ORM\Column(name: 'role_name', length: 32)]
    private string $role;

    #[ORM\Id]
    #[ORM\Column(name: 'section', length: 40)]
    private string $section;

    #[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
    private bool $enabled;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'updated_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $role, string $section, bool $enabled, ?User $updatedBy, \DateTimeImmutable $now)
    {
        $this->role = $role;
        $this->section = $section;
        $this->enabled = $enabled;
        $this->updatedBy = $updatedBy;
        $this->updatedAt = $now;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getSection(): string
    {
        return $this->section;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function change(bool $enabled, ?User $by, \DateTimeImmutable $now): void
    {
        $this->enabled = $enabled;
        $this->updatedBy = $by;
        $this->updatedAt = $now;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
