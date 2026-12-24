<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserTigiPreferenceRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Per-account Tigi and WhatsApp visibility. Absence means the browser preference applies.
 */
#[ORM\Entity(repositoryClass: UserTigiPreferenceRepository::class)]
#[ORM\Table(name: 'user_tigi_preferences')]
class UserTigiPreference
{
    #[ORM\Id]
    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'show_tigi')]
    private bool $showTigi;

    #[ORM\Column(name: 'show_whatsapp')]
    private bool $showWhatsapp;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(User $user, bool $showTigi, bool $showWhatsapp, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->showTigi = $showTigi;
        $this->showWhatsapp = $showWhatsapp;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    public static function create(User $user, bool $showTigi, bool $showWhatsapp, \DateTimeImmutable $now): self
    {
        return new self($user, $showTigi, $showWhatsapp, $now);
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function showsTigi(): bool
    {
        return $this->showTigi;
    }

    public function showsWhatsapp(): bool
    {
        return $this->showWhatsapp;
    }

    public function revise(bool $showTigi, bool $showWhatsapp, \DateTimeImmutable $now): void
    {
        $this->showTigi = $showTigi;
        $this->showWhatsapp = $showWhatsapp;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
