<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\HomepageSectionLayoutRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Persisted ordering and visibility configuration for the public homepage sections.
 *
 * Only section keys and visibility flags are stored; templates remain fixed in code.
 */
#[ORM\Entity(repositoryClass: HomepageSectionLayoutRepository::class)]
#[ORM\Table(name: 'homepage_section_layouts')]
#[ORM\UniqueConstraint(name: 'uniq_homepage_section_layout_key', columns: ['layout_key'])]
#[ORM\Index(name: 'idx_homepage_section_layout_updated_by', columns: ['updated_by_id'])]
class HomepageSectionLayout
{
    public const DEFAULT_KEY = 'default';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'layout_key', length: 32)]
    private string $layoutKey;

    /**
     * @var list<array{key: string, visible: bool}>
     */
    #[ORM\Column(name: 'sections_config', type: Types::JSON)]
    private array $sectionsConfig;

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
     * @param list<array{key: string, visible: bool}> $sectionsConfig
     */
    private function __construct(
        array $sectionsConfig,
        User $updatedBy,
        \DateTimeImmutable $now,
        int $version,
    ) {
        $this->id = new UuidV7();
        $this->layoutKey = self::DEFAULT_KEY;
        $this->sectionsConfig = $sectionsConfig;
        $this->updatedBy = $updatedBy;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->version = $version;
    }

    /**
     * @param list<array{key: string, visible: bool}> $sectionsConfig
     */
    public static function createDefault(array $sectionsConfig, User $actor, \DateTimeImmutable $now): self
    {
        return new self($sectionsConfig, $actor, $now, 1);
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
     * @return list<array{key: string, visible: bool}>
     */
    public function getSectionsConfig(): array
    {
        return $this->sectionsConfig;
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
