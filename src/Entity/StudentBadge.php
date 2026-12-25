<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * X03 oyunlaştırma: a badge the student earned, kept so it is never lost when older
 * activity falls outside the window the achievements are computed from.
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_badges')]
class StudentBadge
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'badge_key', length: 40)]
    private string $badgeKey;

    #[ORM\Column(name: 'awarded_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $awardedAt;

    public function __construct(User $user, string $badgeKey, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->badgeKey = $badgeKey;
        $this->awardedAt = UtcInstant::ensure($now);
    }

    public function getBadgeKey(): string
    {
        return $this->badgeKey;
    }

    public function getAwardedAt(): \DateTimeImmutable
    {
        return $this->awardedAt;
    }
}
