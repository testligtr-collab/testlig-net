<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\TigiChannel;
use App\Enum\TigiSection;
use App\Repository\TigiAnswerRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One prepared Tigi answer. Buttons store named routes only; free URLs are rejected.
 *
 * @phpstan-type TigiButton array{etiket: string, route: string}
 */
#[ORM\Entity(repositoryClass: TigiAnswerRepository::class)]
#[ORM\Table(name: 'tigi_answers')]
#[ORM\UniqueConstraint(name: 'uniq_tigi_answer_source', columns: ['source_id'])]
#[ORM\Index(name: 'idx_tigi_answer_section_position', columns: ['section', 'position', 'id'])]
#[ORM\Index(name: 'idx_tigi_answer_created_by', columns: ['created_by_id'])]
#[ORM\Index(name: 'idx_tigi_answer_updated_by', columns: ['updated_by_id'])]
class TigiAnswer
{
    public const SOURCE_ID_MAX = 64;
    public const QUESTION_MAX = 180;
    public const ANSWER_MAX = 1000;
    public const KEYWORD_MAX = 80;
    public const KEYWORDS_MAX = 24;
    public const BUTTONS_MAX = 3;
    public const BUTTON_LABEL_MAX = 80;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'source_id', length: self::SOURCE_ID_MAX)]
    private string $sourceId;

    #[ORM\Column(length: 16, enumType: TigiSection::class)]
    private TigiSection $section;

    #[ORM\Column(length: 16, enumType: TigiChannel::class)]
    private TigiChannel $channel;

    #[ORM\Column(length: self::QUESTION_MAX)]
    private string $question;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $keywords;

    #[ORM\Column(type: Types::TEXT, length: 65535)]
    private string $answer;

    /** @var list<TigiButton> */
    #[ORM\Column(type: Types::JSON)]
    private array $buttons;

    #[ORM\Column]
    private int $position;

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(name: 'needs_review')]
    private bool $needsReview = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'created_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'updated_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<string>     $keywords
     * @param list<TigiButton> $buttons
     */
    private function __construct(
        string $sourceId,
        TigiSection $section,
        TigiChannel $channel,
        string $question,
        array $keywords,
        string $answer,
        array $buttons,
        int $position,
        bool $needsReview,
        ?User $actor,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->sourceId = $sourceId;
        $this->section = $section;
        $this->channel = $channel;
        $this->question = $question;
        $this->keywords = $keywords;
        $this->answer = $answer;
        $this->buttons = $buttons;
        $this->position = $position;
        $this->needsReview = $needsReview;
        $this->createdBy = $actor;
        $this->updatedBy = $actor;
        $now = UtcInstant::ensure($now);
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * @param list<string>     $keywords
     * @param list<TigiButton> $buttons
     */
    public static function create(
        string $sourceId,
        TigiSection $section,
        TigiChannel $channel,
        string $question,
        array $keywords,
        string $answer,
        array $buttons,
        int $position,
        bool $needsReview,
        ?User $actor,
        \DateTimeImmutable $now,
    ): self {
        return new self(
            self::requireSourceId($sourceId),
            $section,
            $channel,
            self::requireQuestion($question),
            self::requireKeywords($keywords),
            self::requireAnswer($answer),
            self::requireButtons($buttons),
            self::requirePosition($position),
            $needsReview,
            $actor,
            $now,
        );
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSourceId(): string
    {
        return $this->sourceId;
    }

    public function getSection(): TigiSection
    {
        return $this->section;
    }

    public function getChannel(): TigiChannel
    {
        return $this->channel;
    }

    public function getQuestion(): string
    {
        return $this->question;
    }

    /**
     * @return list<string>
     */
    public function getKeywords(): array
    {
        return $this->keywords;
    }

    public function getAnswer(): string
    {
        return $this->answer;
    }

    /**
     * @return list<TigiButton>
     */
    public function getButtons(): array
    {
        return $this->buttons;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function needsReview(): bool
    {
        return $this->needsReview;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param list<string>     $keywords
     * @param list<TigiButton> $buttons
     */
    public function revise(
        TigiChannel $channel,
        string $question,
        array $keywords,
        string $answer,
        array $buttons,
        int $position,
        bool $active,
        bool $needsReview,
        User $actor,
        \DateTimeImmutable $now,
    ): void {
        $this->channel = $channel;
        $this->question = self::requireQuestion($question);
        $this->keywords = self::requireKeywords($keywords);
        $this->answer = self::requireAnswer($answer);
        $this->buttons = self::requireButtons($buttons);
        $this->position = self::requirePosition($position);
        $this->active = $active;
        $this->needsReview = $needsReview;
        $this->updatedBy = $actor;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    private static function requireSourceId(string $sourceId): string
    {
        $sourceId = trim($sourceId);
        if (1 !== preg_match('/^[a-z0-9][a-z0-9\-]{0,63}$/', $sourceId)) {
            throw new \InvalidArgumentException('Tigi source id is invalid.');
        }

        return $sourceId;
    }

    private static function requireQuestion(string $question): string
    {
        $question = trim($question);
        if ('' === $question || mb_strlen($question) > self::QUESTION_MAX) {
            throw new \InvalidArgumentException('Tigi question is invalid.');
        }

        return $question;
    }

    /**
     * @param list<string> $keywords
     *
     * @return list<string>
     */
    private static function requireKeywords(array $keywords): array
    {
        if ([] === $keywords || \count($keywords) > self::KEYWORDS_MAX) {
            throw new \InvalidArgumentException('Tigi keywords are invalid.');
        }
        $clean = [];
        foreach ($keywords as $keyword) {
            $keyword = trim($keyword);
            if ('' === $keyword || mb_strlen($keyword) > self::KEYWORD_MAX) {
                throw new \InvalidArgumentException('Tigi keyword is invalid.');
            }
            $clean[] = $keyword;
        }

        return $clean;
    }

    private static function requireAnswer(string $answer): string
    {
        $answer = trim($answer);
        if ('' === $answer || mb_strlen($answer) > self::ANSWER_MAX) {
            throw new \InvalidArgumentException('Tigi answer is invalid.');
        }

        return $answer;
    }

    /**
     * @param list<TigiButton> $buttons
     *
     * @return list<TigiButton>
     */
    private static function requireButtons(array $buttons): array
    {
        if (\count($buttons) > self::BUTTONS_MAX) {
            throw new \InvalidArgumentException('Tigi answer has too many buttons.');
        }
        $clean = [];
        foreach ($buttons as $button) {
            $label = trim($button['etiket']);
            $route = trim($button['route']);
            if ('' === $label || mb_strlen($label) > self::BUTTON_LABEL_MAX || '' === $route) {
                throw new \InvalidArgumentException('Tigi button is invalid.');
            }
            $clean[] = ['etiket' => $label, 'route' => $route];
        }

        return $clean;
    }

    private static function requirePosition(int $position): int
    {
        if ($position < 1) {
            throw new \InvalidArgumentException('Tigi position must be positive.');
        }

        return $position;
    }
}
