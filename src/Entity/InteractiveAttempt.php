<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\InteractiveAttemptRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One finished interactive play by a signed-in student. Scores are stored only after range checks.
 */
#[ORM\Entity(repositoryClass: InteractiveAttemptRepository::class)]
#[ORM\Table(name: 'interactive_attempts')]
#[ORM\Index(name: 'idx_ia_user_finished', columns: ['user_id', 'finished_at'])]
#[ORM\Index(name: 'idx_ia_user_content', columns: ['user_id', 'content_id'])]
class InteractiveAttempt
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'content_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private LearningContent $content;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'revision_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private LearningContentRevision $revision;

    #[ORM\Column(name: 'content_hash', length: 64)]
    private string $contentHash;

    #[ORM\Column]
    private int $score;

    #[ORM\Column]
    private int $correct;

    #[ORM\Column]
    private int $wrong;

    #[ORM\Column(name: 'best_streak', nullable: true)]
    private ?int $bestStreak;

    #[ORM\Column(name: 'duration_seconds')]
    private int $durationSeconds;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $finishedAt;

    private function __construct(
        User $user,
        LearningContent $content,
        LearningContentRevision $revision,
        string $contentHash,
        int $score,
        int $correct,
        int $wrong,
        ?int $bestStreak,
        int $durationSeconds,
        \DateTimeImmutable $startedAt,
        \DateTimeImmutable $finishedAt,
    ) {
        $this->id = new UuidV7();
        $this->user = $user;
        $this->content = $content;
        $this->revision = $revision;
        $this->contentHash = $contentHash;
        $this->score = $score;
        $this->correct = $correct;
        $this->wrong = $wrong;
        $this->bestStreak = $bestStreak;
        $this->durationSeconds = $durationSeconds;
        $this->startedAt = $startedAt;
        $this->finishedAt = $finishedAt;
    }

    public static function record(
        User $user,
        LearningContent $content,
        LearningContentRevision $revision,
        int $score,
        int $correct,
        int $wrong,
        ?int $bestStreak,
        int $durationSeconds,
        \DateTimeImmutable $finishedAt,
    ): self {
        $startedAt = $finishedAt->modify('-'.$durationSeconds.' seconds');

        return new self(
            $user,
            $content,
            $revision,
            $revision->getContentHash(),
            $score,
            $correct,
            $wrong,
            $bestStreak,
            $durationSeconds,
            $startedAt,
            $finishedAt,
        );
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getContent(): LearningContent
    {
        return $this->content;
    }

    public function getRevision(): LearningContentRevision
    {
        return $this->revision;
    }

    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    public function getScore(): int
    {
        return $this->score;
    }

    public function getCorrect(): int
    {
        return $this->correct;
    }

    public function getWrong(): int
    {
        return $this->wrong;
    }

    public function getBestStreak(): ?int
    {
        return $this->bestStreak;
    }

    public function getDurationSeconds(): int
    {
        return $this->durationSeconds;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): \DateTimeImmutable
    {
        return $this->finishedAt;
    }
}
