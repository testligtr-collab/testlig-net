<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\QnaAnswerRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Single expert answer for a QnaQuestion. Database unique constraint prevents duplicates.
 *
 * @internal prefer QnaAnswerManager
 */
#[ORM\Entity(repositoryClass: QnaAnswerRepository::class)]
#[ORM\Table(name: 'qna_answers')]
#[ORM\UniqueConstraint(name: 'uniq_qna_answer_question', columns: ['question_id'])]
#[ORM\Index(name: 'idx_qna_a_answered_by_created', columns: ['answered_by_id', 'created_at'])]
class QnaAnswer
{
    public const ANSWER_MIN = 5;
    public const ANSWER_MAX = 4000;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'question_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private QnaQuestion $question;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'answered_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $answeredBy;

    #[ORM\Column(name: 'answer_text', type: Types::TEXT, length: 65535)]
    private string $answerText;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    private function __construct(
        QnaQuestion $question,
        User $answeredBy,
        string $answerText,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->question = $question;
        $this->answeredBy = $answeredBy;
        $this->answerText = $answerText;
        $this->createdAt = UtcInstant::ensure($now);
    }

    /**
     * @internal prefer QnaAnswerManager
     */
    public static function record(
        QnaQuestion $question,
        User $answeredBy,
        string $answerText,
        \DateTimeImmutable $now,
    ): self {
        return new self($question, $answeredBy, $answerText, $now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getQuestion(): QnaQuestion
    {
        return $this->question;
    }

    public function getAnsweredBy(): User
    {
        return $this->answeredBy;
    }

    public function getAnswerText(): string
    {
        return $this->answerText;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Prevent VarDumper / Symfony debug error pages from exposing answer text.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => isset($this->id) ? $this->id->toRfc4122() : null,
        ];
    }
}
