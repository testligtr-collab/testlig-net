<?php

declare(strict_types=1);

namespace App\PlatformSettings;

use App\Entity\PlatformSettings;
use App\Enum\PlatformBannerTone;
use App\FeatureFlag\FeatureFlag;
use Symfony\Component\Uid\Uuid;

/**
 * Immutable, cache-friendly view of the platform settings row (or the code defaults when no row exists).
 */
final class PlatformSettingsSnapshot
{
    /**
     * @param array<string, bool> $featureFlags explicit on/off states by flag key; absent key means ON
     */
    public function __construct(
        public readonly bool $maintenanceEnabled,
        public readonly string $maintenanceMessage,
        public readonly bool $bannerEnabled,
        public readonly string $bannerText,
        public readonly PlatformBannerTone $bannerTone,
        public readonly ?string $bannerLinkPageId,
        public readonly ?\DateTimeImmutable $bannerStartsAt,
        public readonly ?\DateTimeImmutable $bannerEndsAt,
        public readonly int $version,
        public readonly ?\DateTimeImmutable $updatedAt,
        public readonly bool $hasRecord,
        public readonly array $featureFlags = [],
        public readonly ?string $uploadStorageProvider = null,
        public readonly ?string $imageStorageProvider = null,
        public readonly ?string $backupStorageProvider = null,
    ) {
    }

    public static function defaults(): self
    {
        return new self(false, '', false, '', PlatformBannerTone::Info, null, null, null, 0, null, false);
    }

    /**
     * @param array<string, mixed> $row raw DBAL row from platform_settings
     */
    public static function fromRow(array $row): self
    {
        $linkRaw = $row['banner_link_page_id'] ?? null;
        $linkId = \is_string($linkRaw) && '' !== $linkRaw ? Uuid::fromBinary($linkRaw)->toRfc4122() : null;

        return new self(
            (bool) $row['maintenance_enabled'],
            (string) $row['maintenance_message'],
            (bool) $row['banner_enabled'],
            (string) $row['banner_text'],
            PlatformBannerTone::tryFrom((string) $row['banner_tone']) ?? PlatformBannerTone::Info,
            $linkId,
            self::utc($row['banner_starts_at'] ?? null),
            self::utc($row['banner_ends_at'] ?? null),
            (int) $row['version'],
            self::utc($row['updated_at'] ?? null),
            true,
            self::parseFeatureFlags($row['feature_flags'] ?? null),
            self::parseUploadProvider($row['upload_storage_provider'] ?? null),
            self::parseUploadProvider($row['image_storage_provider'] ?? null),
            self::parseUploadProvider($row['backup_storage_provider'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toCache(): array
    {
        return [
            'maintenance_enabled' => $this->maintenanceEnabled,
            'maintenance_message' => $this->maintenanceMessage,
            'banner_enabled' => $this->bannerEnabled,
            'banner_text' => $this->bannerText,
            'banner_tone' => $this->bannerTone->value,
            'banner_link_page_id' => $this->bannerLinkPageId,
            'banner_starts_at' => $this->bannerStartsAt?->getTimestamp(),
            'banner_ends_at' => $this->bannerEndsAt?->getTimestamp(),
            'version' => $this->version,
            'updated_at' => $this->updatedAt?->getTimestamp(),
            'has_record' => $this->hasRecord,
            'feature_flags' => $this->featureFlags,
            'upload_storage_provider' => $this->uploadStorageProvider,
            'image_storage_provider' => $this->imageStorageProvider,
            'backup_storage_provider' => $this->backupStorageProvider,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromCache(array $data): self
    {
        $ts = static fn (mixed $v): ?\DateTimeImmutable => \is_int($v)
            ? (new \DateTimeImmutable('@'.$v))->setTimezone(new \DateTimeZone('UTC'))
            : null;
        $link = $data['banner_link_page_id'] ?? null;

        return new self(
            (bool) ($data['maintenance_enabled'] ?? false),
            (string) ($data['maintenance_message'] ?? ''),
            (bool) ($data['banner_enabled'] ?? false),
            (string) ($data['banner_text'] ?? ''),
            PlatformBannerTone::tryFrom((string) ($data['banner_tone'] ?? 'info')) ?? PlatformBannerTone::Info,
            \is_string($link) && '' !== $link ? $link : null,
            $ts($data['banner_starts_at'] ?? null),
            $ts($data['banner_ends_at'] ?? null),
            (int) ($data['version'] ?? 0),
            $ts($data['updated_at'] ?? null),
            (bool) ($data['has_record'] ?? false),
            self::parseFeatureFlags($data['feature_flags'] ?? null),
            self::parseUploadProvider($data['upload_storage_provider'] ?? null),
            self::parseUploadProvider($data['image_storage_provider'] ?? null),
            self::parseUploadProvider($data['backup_storage_provider'] ?? null),
        );
    }

    /**
     * Missing, unknown or corrupt state uses the flag default.
     * Public modules stay available. Bot protection stays off.
     */
    public function isFeatureEnabled(FeatureFlag $flag): bool
    {
        return $this->featureFlags[$flag->value] ?? $flag->defaultEnabled();
    }

    /**
     * Reads the stored JSON column (or a cached array): keeps only known flag keys with boolean values,
     * anything corrupt degrades to an empty map, which means each flag uses its own default.
     *
     * @return array<string, bool>
     */
    public static function parseFeatureFlags(mixed $raw): array
    {
        if (\is_string($raw)) {
            try {
                $raw = json_decode($raw, true, 8, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [];
            }
        }
        if (!\is_array($raw)) {
            return [];
        }

        $flags = [];
        foreach (FeatureFlag::cases() as $flag) {
            if (isset($raw[$flag->value]) && \is_bool($raw[$flag->value])) {
                $flags[$flag->value] = $raw[$flag->value];
            }
        }

        return $flags;
    }

    public static function parseUploadProvider(mixed $raw): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }
        $provider = strtolower(trim($raw));

        return \in_array($provider, ['local', 'bunny', 'r2'], true) ? $provider : null;
    }

    public function effectiveMaintenanceMessage(): string
    {
        return '' !== trim($this->maintenanceMessage) ? $this->maintenanceMessage : PlatformSettings::DEFAULT_MAINTENANCE_MESSAGE;
    }

    /**
     * Banner is visible only when enabled, has text, and now is inside the optional [start, end) window.
     */
    public function isBannerActiveAt(\DateTimeImmutable $now): bool
    {
        if (!$this->bannerEnabled || '' === $this->bannerText) {
            return false;
        }
        if (null !== $this->bannerStartsAt && $now < $this->bannerStartsAt) {
            return false;
        }
        if (null !== $this->bannerEndsAt && $now >= $this->bannerEndsAt) {
            return false;
        }

        return true;
    }

    /**
     * Short stable token that changes whenever the settings are saved; used for the dismiss key.
     */
    public function bannerHash(): string
    {
        return substr(hash('sha256', $this->version.'|'.($this->updatedAt?->getTimestamp() ?? 0).'|'.$this->bannerText), 0, 12);
    }

    private static function utc(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }

        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
