<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\HeroSlideLayoutRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Persisted slide configuration for the public homepage hero.
 *
 * Only plain-text titles/leads plus code-registered image and button-target keys
 * are stored; image paths, alternative texts, and button URLs stay code-defined.
 * A missing row means the code-defined default hero renders verbatim.
 */
#[ORM\Entity(repositoryClass: HeroSlideLayoutRepository::class)]
#[ORM\Table(name: 'hero_slide_layouts')]
#[ORM\UniqueConstraint(name: 'uniq_hero_slide_layout_key', columns: ['layout_key'])]
#[ORM\Index(name: 'idx_hero_slide_layout_updated_by', columns: ['updated_by_id'])]
class HeroSlideLayout
{
    public const DEFAULT_KEY = 'default';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'layout_key', length: 32)]
    private string $layoutKey;

    /**
     * @var list<array{title: string, lead: string, image: string, button_target: string|null, button_label: string|null}>
     */
    #[ORM\Column(name: 'slides_config', type: Types::JSON)]
    private array $slidesConfig;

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
     * @param list<array{title: string, lead: string, image: string, button_target: string|null, button_label: string|null}> $slidesConfig
     */
    private function __construct(
        array $slidesConfig,
        User $updatedBy,
        \DateTimeImmutable $now,
        int $version,
    ) {
        $this->id = new UuidV7();
        $this->layoutKey = self::DEFAULT_KEY;
        $this->slidesConfig = $slidesConfig;
        $this->updatedBy = $updatedBy;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->version = $version;
    }

    /**
     * @param list<array{title: string, lead: string, image: string, button_target: string|null, button_label: string|null}> $slidesConfig
     */
    public static function createDefault(array $slidesConfig, User $actor, \DateTimeImmutable $now): self
    {
        return new self($slidesConfig, $actor, $now, 1);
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
     * @return list<array{title: string, lead: string, image: string, button_target: string|null, button_label: string|null}>
     */
    public function getSlidesConfig(): array
    {
        return $this->slidesConfig;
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
