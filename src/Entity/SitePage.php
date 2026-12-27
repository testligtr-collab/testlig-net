<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SitePageStatus;
use App\Exception\SitePageException;
use App\Repository\SitePageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity(repositoryClass: SitePageRepository::class)]
#[ORM\Table(name: 'site_pages')]
#[ORM\UniqueConstraint(name: 'uniq_site_page_slug', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'uniq_site_page_create_token', columns: ['create_token'])]
#[ORM\Index(name: 'idx_site_page_status_published', columns: ['status', 'published_at', 'id'])]
#[ORM\Index(name: 'idx_site_page_status_updated', columns: ['status', 'updated_at', 'id'])]
#[ORM\Index(name: 'idx_site_page_author', columns: ['author_id'])]
#[ORM\Index(name: 'idx_site_page_last_editor', columns: ['last_editor_id'])]
#[ORM\Index(name: 'idx_site_page_published_by', columns: ['published_by_id'])]
#[ORM\Index(name: 'idx_site_page_unpublished_by', columns: ['unpublished_by_id'])]
class SitePage
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $author;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'last_editor_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $lastEditor;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'published_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $publishedBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'unpublished_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $unpublishedBy = null;

    #[ORM\Column(length: 180)]
    private string $title;

    #[ORM\Column(length: 80)]
    private string $slug;

    #[ORM\Column(name: 'create_token', length: 64, nullable: true)]
    private ?string $createToken;

    #[ORM\Column(length: 500)]
    private string $summary;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    /**
     * Optional per-page search overrides. Null means "fall back to the page
     * title/summary"; existing rows predate the columns and stay null.
     */
    #[ORM\Column(name: 'seo_title', length: 70, nullable: true)]
    private ?string $seoTitle = null;

    #[ORM\Column(name: 'seo_description', length: 300, nullable: true)]
    private ?string $seoDescription = null;

    #[ORM\Column(name: 'og_title', length: 95, nullable: true)]
    private ?string $ogTitle = null;

    #[ORM\Column(name: 'og_description', length: 300, nullable: true)]
    private ?string $ogDescription = null;

    #[ORM\Column(length: 32, enumType: SitePageStatus::class)]
    private SitePageStatus $status;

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
        \DateTimeImmutable $now,
        ?string $createToken = null,
        ?string $seoTitle = null,
        ?string $seoDescription = null,
        ?string $ogTitle = null,
        ?string $ogDescription = null,
    ) {
        $this->id = new UuidV7();
        $this->author = $author;
        $this->lastEditor = $author;
        $this->title = $title;
        $this->slug = $slug;
        $this->summary = $summary;
        $this->body = $body;
        $this->seoTitle = $seoTitle;
        $this->seoDescription = $seoDescription;
        $this->ogTitle = $ogTitle;
        $this->ogDescription = $ogDescription;
        $this->status = SitePageStatus::Draft;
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
        \DateTimeImmutable $now,
        ?string $createToken = null,
        ?string $seoTitle = null,
        ?string $seoDescription = null,
        ?string $ogTitle = null,
        ?string $ogDescription = null,
    ): self {
        return new self($author, $title, $slug, $summary, $body, $now, $createToken, $seoTitle, $seoDescription, $ogTitle, $ogDescription);
    }

    /**
     * The slug may change only until the first publication. Once a page has ever been
     * published, its visitor URL stays fixed even across unpublish/republish cycles.
     */
    public function slugLocked(): bool
    {
        return null !== $this->publishedAt;
    }

    /**
     * @param array{seo_title?: ?string, seo_description?: ?string, og_title?: ?string, og_description?: ?string}|null $seoFields null keeps the stored SEO values untouched (field absent from the submitted form)
     */
    public function revise(
        User $editor,
        string $title,
        string $slug,
        string $summary,
        string $body,
        \DateTimeImmutable $now,
        ?array $seoFields = null,
    ): void {
        if (!$this->status->canEdit()) {
            throw SitePageException::invalidTransition('Yayındaki sayfa doğrudan düzenlenemez; önce yayından kaldırın.');
        }
        if ($slug !== $this->slug && $this->slugLocked()) {
            throw SitePageException::invalidTransition('Sayfa ilk kez yayımlandıktan sonra adresi değiştirilemez.');
        }
        $this->title = $title;
        $this->slug = $slug;
        $this->summary = $summary;
        $this->body = $body;
        if (null !== $seoFields) {
            if (\array_key_exists('seo_title', $seoFields)) {
                $this->seoTitle = $seoFields['seo_title'];
            }
            if (\array_key_exists('seo_description', $seoFields)) {
                $this->seoDescription = $seoFields['seo_description'];
            }
            if (\array_key_exists('og_title', $seoFields)) {
                $this->ogTitle = $seoFields['og_title'];
            }
            if (\array_key_exists('og_description', $seoFields)) {
                $this->ogDescription = $seoFields['og_description'];
            }
        }
        $this->lastEditor = $editor;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function markPublished(User $actor, \DateTimeImmutable $now): void
    {
        if (!$this->status->canPublish()) {
            throw SitePageException::invalidTransition();
        }
        $this->status = SitePageStatus::Published;
        $this->publishedBy = $actor;
        $this->publishedAt = $now;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function markUnpublished(User $actor, \DateTimeImmutable $now): void
    {
        if (!$this->status->canUnpublish()) {
            throw SitePageException::invalidTransition();
        }
        $this->status = SitePageStatus::Unpublished;
        $this->unpublishedBy = $actor;
        $this->unpublishedAt = $now;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getLastEditor(): User
    {
        return $this->lastEditor;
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

    public function getSeoTitle(): ?string
    {
        return $this->seoTitle;
    }

    public function getSeoDescription(): ?string
    {
        return $this->seoDescription;
    }

    public function getOgTitle(): ?string
    {
        return $this->ogTitle;
    }

    public function getOgDescription(): ?string
    {
        return $this->ogDescription;
    }

    public function getStatus(): SitePageStatus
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
