<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Görev 91: a question the student saved from their own finished result page.
 * Key is "<test code>:<position>", the same address Yanlışlarım uses.
 * Question text is not copied; the list reads it through the result reader.
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_saved_questions')]
#[ORM\Index(name: 'idx_ssq_user_saved', columns: ['user_id', 'saved_at'])]
class StudentSavedQuestion
{
    public const NOTE_MAX = 300;

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'item_key', length: 64)]
    private string $itemKey;

    #[ORM\Column(name: 'note', length: self::NOTE_MAX, nullable: true)]
    private ?string $note;

    #[ORM\Column(name: 'saved_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $savedAt;

    public function __construct(User $user, string $itemKey, \DateTimeImmutable $now, ?string $note = null)
    {
        $this->user = $user;
        $this->itemKey = $itemKey;
        $this->savedAt = UtcInstant::ensure($now);
        $this->note = $note;
    }

    public function getItemKey(): string
    {
        return $this->itemKey;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getSavedAt(): \DateTimeImmutable
    {
        return $this->savedAt;
    }

    public function changeNote(?string $note): void
    {
        $this->note = $note;
    }
}
