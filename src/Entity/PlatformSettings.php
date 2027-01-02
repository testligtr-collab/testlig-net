<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PlatformBannerTone;
use App\Repository\PlatformSettingsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Single-row platform settings: maintenance mode and the site-wide announcement banner.
 *
 * A missing row means maintenance off and no banner. Rows are written through
 * {@see PlatformSettingsRepository} compare-and-set statements only; this class
 * exists for the schema and read hydration.
 */
#[ORM\Entity(repositoryClass: PlatformSettingsRepository::class)]
#[ORM\Table(name: 'platform_settings')]
#[ORM\UniqueConstraint(name: 'uniq_platform_settings_key', columns: ['settings_key'])]
#[ORM\Index(name: 'idx_platform_settings_banner_page', columns: ['banner_link_page_id'])]
#[ORM\Index(name: 'idx_platform_settings_updated_by', columns: ['updated_by_id'])]
class PlatformSettings
{
    public const DEFAULT_KEY = 'platform';
    public const MAINTENANCE_MESSAGE_MAX = 300;
    public const BANNER_TEXT_MAX = 160;
    public const DEFAULT_MAINTENANCE_MESSAGE = 'Testlig kısa bir bakımda. Lütfen birazdan tekrar deneyin.';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'settings_key', length: 32)]
    private string $settingsKey = self::DEFAULT_KEY;

    #[ORM\Column(name: 'maintenance_enabled', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $maintenanceEnabled = false;

    #[ORM\Column(name: 'maintenance_message', length: 300, options: ['default' => ''])]
    private string $maintenanceMessage = '';

    #[ORM\Column(name: 'banner_enabled', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $bannerEnabled = false;

    #[ORM\Column(name: 'banner_text', length: 160, options: ['default' => ''])]
    private string $bannerText = '';

    #[ORM\Column(name: 'banner_tone', length: 16, enumType: PlatformBannerTone::class, options: ['default' => 'info'])]
    private PlatformBannerTone $bannerTone = PlatformBannerTone::Info;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'banner_link_page_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?SitePage $bannerLinkPage = null;

    #[ORM\Column(name: 'banner_starts_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $bannerStartsAt = null;

    #[ORM\Column(name: 'banner_ends_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $bannerEndsAt = null;

    /**
     * M32 feature flag states keyed by {@see \App\FeatureFlag\FeatureFlag} value; NULL means every flag is ON.
     *
     * @var array<string, bool>|null
     */
    #[ORM\Column(name: 'feature_flags', type: Types::JSON, nullable: true)]
    private ?array $featureFlags = null;

    /** Null keeps the environment upload provider until a SuperAdmin saves a tested choice. */
    #[ORM\Column(name: 'upload_storage_provider', length: 16, nullable: true)]
    private ?string $uploadStorageProvider = null;

    /** Question images; null follows upload_storage_provider (31.12.2026). */
    #[ORM\Column(name: 'image_storage_provider', length: 16, nullable: true)]
    private ?string $imageStorageProvider = null;

    /** Database backups; null = automatic (R2, else Bunny). */
    #[ORM\Column(name: 'backup_storage_provider', length: 16, nullable: true)]
    private ?string $backupStorageProvider = null;

    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true, 'default' => 0])]
    private int $version = 0;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'updated_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(\DateTimeImmutable $now)
    {
        $this->id = new UuidV7();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public static function newRecord(\DateTimeImmutable $now): self
    {
        return new self($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSettingsKey(): string
    {
        return $this->settingsKey;
    }

    public function isMaintenanceEnabled(): bool
    {
        return $this->maintenanceEnabled;
    }

    public function getMaintenanceMessage(): string
    {
        return $this->maintenanceMessage;
    }

    public function isBannerEnabled(): bool
    {
        return $this->bannerEnabled;
    }

    public function getBannerText(): string
    {
        return $this->bannerText;
    }

    public function getBannerTone(): PlatformBannerTone
    {
        return $this->bannerTone;
    }

    public function getBannerLinkPage(): ?SitePage
    {
        return $this->bannerLinkPage;
    }

    public function getBannerStartsAt(): ?\DateTimeImmutable
    {
        return $this->bannerStartsAt;
    }

    public function getBannerEndsAt(): ?\DateTimeImmutable
    {
        return $this->bannerEndsAt;
    }

    /**
     * @return array<string, bool>|null
     */
    public function getFeatureFlags(): ?array
    {
        return $this->featureFlags;
    }

    public function getUploadStorageProvider(): ?string
    {
        return $this->uploadStorageProvider;
    }

    public function getImageStorageProvider(): ?string
    {
        return $this->imageStorageProvider;
    }

    public function getBackupStorageProvider(): ?string
    {
        return $this->backupStorageProvider;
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
