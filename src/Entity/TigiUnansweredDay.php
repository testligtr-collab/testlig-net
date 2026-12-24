<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TigiUnansweredDayRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Anonymous daily counter of unanswered Tigi questions. The question text is never stored.
 */
#[ORM\Entity(repositoryClass: TigiUnansweredDayRepository::class)]
#[ORM\Table(name: 'tigi_unanswered_days')]
class TigiUnansweredDay
{
    #[ORM\Id]
    #[ORM\Column(name: 'day', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    #[ORM\Column(name: 'unanswered_count')]
    private int $unansweredCount;

    public function __construct(\DateTimeImmutable $day, int $unansweredCount = 0)
    {
        $this->day = $day->setTime(0, 0);
        $this->unansweredCount = $unansweredCount;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getUnansweredCount(): int
    {
        return $this->unansweredCount;
    }
}
