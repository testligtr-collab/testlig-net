<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\BlogPostStatus;
use App\Enum\UserRole;
use App\Exception\BlogPostException;
use App\Repository\BlogPostRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity(repositoryClass: BlogPostRepository::class)]
#[ORM\Table(name: 'blog_posts')]
#[ORM\UniqueConstraint(name: 'uniq_blog_post_slug', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'uniq_blog_post_create_token', columns: ['create_token'])]
#[ORM\Index(name: 'idx_blog_post_status_published', columns: ['status', 'published_at', 'id'])]
#[ORM\Index(name: 'idx_blog_post_status_updated', columns: ['status', 'updated_at', 'id'])]
#[ORM\Index(name: 'idx_blog_post_category', columns: ['category_id'])]
#[ORM\Index(name: 'idx_blog_post_author', columns: ['author_id'])]
#[ORM\Index(name: 'idx_blog_post_last_editor', columns: ['last_content_editor_id'])]
#[ORM\Index(name: 'idx_blog_post_published_by', columns: ['published_by_id'])]
#[ORM\Index(name: 'idx_blog_post_unpublished_by', columns: ['unpublished_by_id'])]
class BlogPost
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'category_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?BlogCategory $category;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $author;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'last_content_editor_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $lastContentEditor;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'published_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $publishedBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'unpublished_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $unpublishedBy = null;

    #[ORM\Column(length: 180)]
    private string $title;

    #[ORM\Column(length: 180)]
    private string $slug;

    #[ORM\Column(name: 'create_token', length: 64, nullable: true)]
    private ?string $createToken;

    #[ORM\Column(length: 500)]
    private string $summary;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    #[ORM\Column(length: 32, enumType: BlogPostStatus::class)]
    private BlogPostStatus $status;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(name: 'unpublished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $unpublishedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true, 'default' => 0])]
    private int $version = 0;

    private function __construct(
        User $author,
        string $title,
        string $slug,
        string $summary,
        string $body,
        ?BlogCategory $category,
        \DateTimeImmutable $now,
        ?string $createToken = null,
    ) {
        $this->id = new UuidV7();
        $this->author = $author;
        $this->lastContentEditor = $author;
        $this->title = $title;
        $this->slug = $slug;
        $this->summary = $summary;
        $this->body = $body;
        $this->category = $category;
        $this->status = BlogPostStatus::Draft;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->createToken = $createToken;
    }

    public static function createDraft(
        User $author,
        string $title,
        string $slug,
        string $summary,
        string $body,
        ?BlogCategory $category,
        \DateTimeImmutable $now,
        ?string $createToken = null,
    ): self {
        return new self($author, $title, $slug, $summary, $body, $category, $now, $createToken);
    }

    /**
     * Slug stays immutable once created so published and previously-published URLs never drift when title changes.
     */
    public function reviseEditorial(
        User $editor,
        string $title,
        string $summary,
        string $body,
        ?BlogCategory $category,
        \DateTimeImmutable $now,
    ): void {
        if (!$this->status->canEdit()) {
            throw BlogPostException::invalidTransition();
        }
        $this->title = $title;
        $this->summary = $summary;
        $this->body = $body;
        $this->category = $category;
        $this->lastContentEditor = $editor;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function blocksPublishBy(User $actor): bool
    {
        // Süper Yönetici en üst yetkidir: kendi yazısını yayımlayabilir.
        if (\in_array(UserRole::SuperAdmin->value, $actor->getRoles(), true)) {
            return false;
        }
        $actorId = $actor->getId();

        return $this->author->getId()->equals($actorId)
            || $this->lastContentEditor->getId()->equals($actorId);
    }

    public function markPublished(User $actor, \DateTimeImmutable $now): void
    {
        if (!$this->status->canPublish()) {
            throw BlogPostException::invalidTransition();
        }
        if (!$this->category instanceof BlogCategory) {
            throw BlogPostException::categoryRequired();
        }
        if ($this->blocksPublishBy($actor)) {
            throw BlogPostException::separationOfDuties();
        }
        $this->status = BlogPostStatus::Published;
        $this->publishedBy = $actor;
        $this->publishedAt = $now;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function markUnpublished(User $actor, \DateTimeImmutable $now): void
    {
        if (!$this->status->canUnpublish()) {
            throw BlogPostException::invalidTransition();
        }
        $this->status = BlogPostStatus::Unpublished;
        $this->unpublishedBy = $actor;
        $this->unpublishedAt = $now;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCategory(): ?BlogCategory
    {
        return $this->category;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getLastContentEditor(): User
    {
        return $this->lastContentEditor;
    }

    public function getPublishedBy(): ?User
    {
        return $this->publishedBy;
    }

    public function getUnpublishedBy(): ?User
    {
        return $this->unpublishedBy;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getCreateToken(): ?string
    {
        return $this->createToken;
    }

    public function getSummary(): string
    {
        return $this->summary;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getStatus(): BlogPostStatus
    {
        return $this->status;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getUnpublishedAt(): ?\DateTimeImmutable
    {
        return $this->unpublishedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}
