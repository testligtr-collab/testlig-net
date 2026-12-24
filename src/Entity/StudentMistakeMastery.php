<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * X02 Yanlışlarım: a wrong or blank question the student later solved correctly in "tekrar çöz".
 * Key is "<test code>:<position>", the same address the result page uses.
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_mistake_mastery')]
class StudentMistakeMastery
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'item_key', length: 64)]
    private string $itemKey;

    #[ORM\Column(name: 'mastered_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $masteredAt;

    public function __construct(User $user, string $itemKey, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->itemKey = $itemKey;
        $this->masteredAt = UtcInstant::ensure($now);
    }

    public function getItemKey(): string
    {
        return $this->itemKey;
    }
}
