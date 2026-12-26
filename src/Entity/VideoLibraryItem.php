<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\VideoLibraryStatus;
use App\LearningContent\Document\VideoEmbed;
use App\Repository\VideoLibraryItemRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * M20-video-library: one independent YouTube/Vimeo record mapped to a catalog topic.
 * Bytes and file upload are not stored here.
 */
#[ORM\Entity(repositoryClass: VideoLibraryItemRepository::class)]
#[ORM\Table(name: 'video_library_items')]
#[ORM\Index(name: 'idx_vli_topic_status', columns: ['catalog_topic_id', 'status'])]
#[ORM\Index(name: 'IDX_VLI_CREATED_BY', columns: ['created_by_id'])]
#[ORM\Index(name: 'IDX_VLI_PUBLISHED_BY', columns: ['published_by_id'])]
class VideoLibraryItem
{
    public const TITLE_MIN = 2;
    public const TITLE_MAX = 180;
    public const DESCRIPTION_MAX = 500;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(length: self::DESCRIPTION_MAX)]
    private string $description;

    #[ORM\Column(length: 16)]
    private string $provider;

    #[ORM\Column(name: 'provider_video_id', length: 32)]
    private string $providerVideoId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'catalog_topic_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private CatalogTopic $topic;

    #[ORM\Column(length: 16, enumType: VideoLibraryStatus::class)]
    private VideoLibraryStatus $status;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'created_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'published_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $publishedBy = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    public function __construct(
        string $title,
        string $description,
        VideoEmbed $embed,
        CatalogTopic $topic,
        User $createdBy,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->title = $title;
        $this->description = $description;
        $this->provider = $embed->provider;
        $this->providerVideoId = $embed->providerVideoId;
        $this->topic = $topic;
        $this->status = VideoLibraryStatus::Draft;
        $this->createdBy = $createdBy;
        $this->createdAt = UtcInstant::ensure($now);
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getProviderVideoId(): string
    {
        return $this->providerVideoId;
    }

    public function embed(): VideoEmbed
    {
        return new VideoEmbed($this->provider, $this->providerVideoId);
    }

    public function getTopic(): CatalogTopic
    {
        return $this->topic;
    }

    public function getStatus(): VideoLibraryStatus
    {
        return $this->status;
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    public function publish(User $actor, \DateTimeImmutable $now): void
    {
        $this->status = VideoLibraryStatus::Published;
        $this->publishedBy = $actor;
        $this->publishedAt = UtcInstant::ensure($now);
        $this->updatedAt = $this->publishedAt;
    }

    public function unpublish(\DateTimeImmutable $now): void
    {
        $this->status = VideoLibraryStatus::Draft;
        $this->publishedBy = null;
        $this->publishedAt = null;
        $this->updatedAt = UtcInstant::ensure($now);
    }
}
