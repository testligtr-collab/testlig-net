<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * "Sınıfım için içerik" (Hüseyin, 31.12.2026): a teacher's own video link or short lesson note for
 * the classes of their personal teacher workspace. Only the chosen classes' students see it; the
 * teacher publishes it without a second publisher (project owner decision, 31.12.2026).
 * PDFs keep going through "Dokümanlarım" and its review.
 */
#[ORM\Entity]
#[ORM\Table(name: 'teacher_class_posts')]
#[ORM\Index(name: 'idx_teacher_class_posts_author', columns: ['author_id', 'created_at'])]
class TeacherClassPost
{
    public const TITLE_MAX = 160;
    public const BODY_MAX = 4000;
    public const KIND_VIDEO = 'video';
    public const KIND_NOTE = 'note';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'institution_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Institution $institution;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $author;

    #[ORM\Column(length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(length: 16)]
    private string $kind;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $provider;

    #[ORM\Column(name: 'provider_video_id', length: 32, nullable: true)]
    private ?string $providerVideoId;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $body;

    #[ORM\Column(name: 'archived_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $archivedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    private function __construct(Institution $institution, User $author, string $title, string $kind, ?string $provider, ?string $providerVideoId, ?string $body, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->institution = $institution;
        $this->author = $author;
        $this->title = $title;
        $this->kind = $kind;
        $this->provider = $provider;
        $this->providerVideoId = $providerVideoId;
        $this->body = $body;
        $this->createdAt = UtcInstant::ensure($now);
    }

    public static function video(Institution $institution, User $author, string $title, string $provider, string $providerVideoId, ?string $body, \DateTimeImmutable $now): self
    {
        return new self($institution, $author, $title, self::KIND_VIDEO, $provider, $providerVideoId, $body, $now);
    }

    public static function note(Institution $institution, User $author, string $title, string $body, \DateTimeImmutable $now): self
    {
        return new self($institution, $author, $title, self::KIND_NOTE, null, null, $body, $now);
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

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
    }

    public function getProviderVideoId(): ?string
    {
        return $this->providerVideoId;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function getArchivedAt(): ?\DateTimeImmutable
    {
        return $this->archivedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
