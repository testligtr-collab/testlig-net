<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * X03 haftalık görev: a weekly quest the student finished. Kept so the bonus points stay earned
 * after the week is over. week = ISO week label such as "2026-W52" (Istanbul calendar).
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_quest_completions')]
class StudentQuestCompletion
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'week', length: 8)]
    private string $week;

    #[ORM\Id]
    #[ORM\Column(name: 'quest_key', length: 32)]
    private string $questKey;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $completedAt;

    public function __construct(User $user, string $week, string $questKey, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->week = $week;
        $this->questKey = $questKey;
        $this->completedAt = UtcInstant::ensure($now);
    }

    public function getWeek(): string
    {
        return $this->week;
    }

    public function getQuestKey(): string
    {
        return $this->questKey;
    }
}
