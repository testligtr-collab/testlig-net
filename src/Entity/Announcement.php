<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AnnouncementAudience;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * M25: an institution announcement for the whole institution or one classroom.
 *
 * @internal prefer AnnouncementManager
 */
#[ORM\Entity]
#[ORM\Table(name: 'announcements')]
#[ORM\Index(name: 'idx_announcement_institution_created', columns: ['institution_id', 'created_at'])]
#[ORM\Index(name: 'idx_announcement_classroom', columns: ['classroom_id'])]
#[ORM\Index(name: 'idx_announcement_author', columns: ['author_id'])]
class Announcement
{
    public const TITLE_MAX = 120;
    public const BODY_MAX = 2000;
    public const DEFAULT_DAYS = 30;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'institution_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Institution $institution;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'classroom_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Classroom $classroom;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $author;

    #[ORM\Column(length: 16, enumType: AnnouncementAudience::class)]
    private AnnouncementAudience $audience;

    #[ORM\Column(length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'archived_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $archivedAt = null;

    private function __construct(Institution $institution, ?Classroom $classroom, User $author, AnnouncementAudience $audience, string $title, string $body, \DateTimeImmutable $now, \DateTimeImmutable $expiresAt)
    {
        $this->id = new UuidV7();
        $this->institution = $institution;
        $this->classroom = $classroom;
        $this->author = $author;
        $this->audience = $audience;
        $this->title = $title;
        $this->body = $body;
        $this->createdAt = UtcInstant::ensure($now);
        $this->expiresAt = UtcInstant::ensure($expiresAt);
    }

    /**
     * @internal prefer AnnouncementManager
     */
    public static function publish(Institution $institution, ?Classroom $classroom, User $author, AnnouncementAudience $audience, string $title, string $body, \DateTimeImmutable $now, \DateTimeImmutable $expiresAt): self
    {
        return new self($institution, $classroom, $author, $audience, $title, $body, $now, $expiresAt);
    }

    public function archive(\DateTimeImmutable $now): void
    {
        $this->archivedAt ??= UtcInstant::ensure($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getInstitution(): Institution
    {
        return $this->institution;
    }

    public function getClassroom(): ?Classroom
    {
        return $this->classroom;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getAudience(): AnnouncementAudience
    {
        return $this->audience;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getArchivedAt(): ?\DateTimeImmutable
    {
        return $this->archivedAt;
    }
}
