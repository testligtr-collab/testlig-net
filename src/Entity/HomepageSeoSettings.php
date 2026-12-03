<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\HomepageSeoSettingsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Persisted SEO/social metadata overrides for the public homepage.
 *
 * Only plain-text overrides plus a code-registered social image key are stored;
 * empty text fields fall back to the code defaults at resolution time. A missing
 * row means the homepage emits exactly today's metadata. This record is fully
 * separate from the hero slide layout and the homepage section layout.
 */
#[ORM\Entity(repositoryClass: HomepageSeoSettingsRepository::class)]
#[ORM\Table(name: 'homepage_seo_settings')]
#[ORM\UniqueConstraint(name: 'uniq_homepage_seo_settings_key', columns: ['settings_key'])]
#[ORM\Index(name: 'idx_homepage_seo_settings_updated_by', columns: ['updated_by_id'])]
class HomepageSeoSettings
{
    public const DEFAULT_KEY = 'homepage';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'settings_key', length: 32)]
    private string $settingsKey;

    /**
     * @var array{title: string, description: string, social_title: string, social_description: string, social_image: string}
     */
    #[ORM\Column(name: 'seo_config', type: Types::JSON)]
    private array $seoConfig;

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
     * @param array{title: string, description: string, social_title: string, social_description: string, social_image: string} $seoConfig
     */
    private function __construct(
        array $seoConfig,
        User $updatedBy,
        \DateTimeImmutable $now,
        int $version,
    ) {
        $this->id = new UuidV7();
        $this->settingsKey = self::DEFAULT_KEY;
        $this->seoConfig = $seoConfig;
        $this->updatedBy = $updatedBy;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->version = $version;
    }

    /**
     * @param array{title: string, description: string, social_title: string, social_description: string, social_image: string} $seoConfig
     */
    public static function createDefault(array $seoConfig, User $actor, \DateTimeImmutable $now): self
    {
        return new self($seoConfig, $actor, $now, 1);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSettingsKey(): string
    {
        return $this->settingsKey;
    }

    /**
     * @return array{title: string, description: string, social_title: string, social_description: string, social_image: string}
     */
    public function getSeoConfig(): array
    {
        return $this->seoConfig;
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
