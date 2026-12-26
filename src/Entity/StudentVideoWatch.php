<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * M20-video-library: one student's "izledim" mark for a topic video.
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_video_watches')]
class StudentVideoWatch
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'watch_key', length: 40)]
    private string $watchKey;

    #[ORM\Column(name: 'watched_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $watchedAt;

    public function __construct(User $user, string $watchKey, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->watchKey = $watchKey;
        $this->watchedAt = UtcInstant::ensure($now);
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getWatchKey(): string
    {
        return $this->watchKey;
    }

    public function getWatchedAt(): \DateTimeImmutable
    {
        return $this->watchedAt;
    }

    public function userId(): Uuid
    {
        return $this->user->getId();
    }
}
