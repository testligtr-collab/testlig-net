<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MenuFooterLayoutRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Persisted ordering and visibility configuration for public header navigation and footer groups.
 *
 * Only catalog-registered group and item keys plus visibility flags are stored; labels, routes,
 * fragments, and templates remain strictly code-defined.
 */
#[ORM\Entity(repositoryClass: MenuFooterLayoutRepository::class)]
#[ORM\Table(name: 'menu_footer_layouts')]
#[ORM\UniqueConstraint(name: 'uniq_menu_footer_layout_key', columns: ['layout_key'])]
#[ORM\Index(name: 'idx_menu_footer_layout_updated_by', columns: ['updated_by_id'])]
class MenuFooterLayout
{
    public const DEFAULT_KEY = 'default';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'layout_key', length: 32)]
    private string $layoutKey;

    /**
     * Group entries plus optional about_page_id (bare SitePage UUID string).
     *
     * @var array<string, list<array{key: string, visible: bool}>|string>
     */
    #[ORM\Column(name: 'layout_config', type: Types::JSON)]
    private array $layoutConfig;

    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true, 'default' => 0])]
    private int $version = 0;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'updated_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param array<string, list<array{key: string, visible: bool}>|string> $layoutConfig
     */
    private function __construct(
        array $layoutConfig,
        User $updatedBy,
        \DateTimeImmutable $now,
        int $version,
    ) {
        $this->id = new UuidV7();
        $this->layoutKey = self::DEFAULT_KEY;
        $this->layoutConfig = $layoutConfig;
        $this->updatedBy = $updatedBy;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->version = $version;
    }

    /**
     * @param array<string, list<array{key: string, visible: bool}>|string> $layoutConfig
     */
    public static function createDefault(array $layoutConfig, User $actor, \DateTimeImmutable $now): self
    {
        return new self($layoutConfig, $actor, $now, 1);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getLayoutKey(): string
    {
        return $this->layoutKey;
    }

    /**
     * @return array<string, list<array{key: string, visible: bool}>|string>
     */
    public function getLayoutConfig(): array
    {
        return $this->layoutConfig;
    }

    public function getVersion(): int
    {
        return $this->version;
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
}
