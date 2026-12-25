<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * X02 aralıklı tekrar: a notebook question the student retried and got wrong again. It comes
 * back for review after a growing gap (1, 2, 4, then 7 days). Same key as
 * {@see StudentMistakeMastery}: "<test code>:<position>".
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_mistake_reviews')]
class StudentMistakeReview
{
    /** Days until the next review after the 1st, 2nd, 3rd and later wrong retries. */
    public const GAPS = [1, 2, 4, 7];

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'item_key', length: 64)]
    private string $itemKey;

    #[ORM\Column(name: 'wrong_retries', type: Types::SMALLINT, options: ['unsigned' => true])]
    private int $wrongRetries = 0;

    #[ORM\Column(name: 'next_review_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $nextReviewAt;

    public function __construct(User $user, string $itemKey, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->itemKey = $itemKey;
        $this->nextReviewAt = UtcInstant::ensure($now);
    }

    public function recordWrong(\DateTimeImmutable $now): void
    {
        $this->wrongRetries = min($this->wrongRetries + 1, 1000);
        $gap = self::GAPS[min($this->wrongRetries, \count(self::GAPS)) - 1];
        $this->nextReviewAt = UtcInstant::ensure($now)->modify('+'.$gap.' days');
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getItemKey(): string
    {
        return $this->itemKey;
    }

    public function getWrongRetries(): int
    {
        return $this->wrongRetries;
    }

    public function getNextReviewAt(): \DateTimeImmutable
    {
        return $this->nextReviewAt;
    }
}
