<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SiteCmsKind;
use App\Enum\SiteCmsStatus;
use App\Repository\SiteCmsItemRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * M29-cms: one FAQ entry, footer link, or homepage featured card.
 * Text is plain; images are not stored here.
 */
#[ORM\Entity(repositoryClass: SiteCmsItemRepository::class)]
#[ORM\Table(name: 'site_cms_items')]
#[ORM\Index(name: 'idx_site_cms_kind_status_pos', columns: ['kind', 'status', 'position', 'id'])]
class SiteCmsItem
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 16, enumType: SiteCmsKind::class)]
    private SiteCmsKind $kind;

    #[ORM\Column(length: 180)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $href;

    #[ORM\Column]
    private int $position;

    #[ORM\Column(length: 16, enumType: SiteCmsStatus::class)]
    private SiteCmsStatus $status;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        SiteCmsKind $kind,
        string $title,
        string $body,
        ?string $href,
        int $position,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->kind = $kind;
        $this->title = $title;
        $this->body = $body;
        $this->href = $href;
        $this->position = $position;
        $this->status = SiteCmsStatus::Draft;
        $this->createdAt = UtcInstant::ensure($now);
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getKind(): SiteCmsKind
    {
        return $this->kind;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getHref(): ?string
    {
        return $this->href;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getStatus(): SiteCmsStatus
    {
        return $this->status;
    }

    public function rewrite(string $title, string $body, ?string $href, \DateTimeImmutable $now): void
    {
        $this->title = $title;
        $this->body = $body;
        $this->href = $href;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    public function moveTo(int $position, \DateTimeImmutable $now): void
    {
        $this->position = $position;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    public function publish(\DateTimeImmutable $now): void
    {
        $this->status = SiteCmsStatus::Published;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    public function unpublish(\DateTimeImmutable $now): void
    {
        $this->status = SiteCmsStatus::Draft;
        $this->updatedAt = UtcInstant::ensure($now);
    }
}
