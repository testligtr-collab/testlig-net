<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Entity\HomepageSeoSettings;
use App\Repository\HomepageSeoSettingsRepository;
use App\Seo\HomepageSocialImageCatalog;
use App\Seo\ResolvedHomepageSeo;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Resolves the homepage SEO/social metadata from the persisted record over the
 * code defaults.
 *
 * Empty text fields fall back field-by-field: social fields first fall back to
 * the resolved search fields, then to the code defaults, so a partial record
 * is always safe. Stored data is re-validated on every read; an unknown image
 * key or an over-length/control-character value is ignored per field, and a
 * structurally corrupt record resolves to the pure defaults, so a bad setting
 * can never break the public homepage. Absolute URLs come from the application
 * URL generator for the homepage route — the same trusted source as the
 * canonical and sitemap URLs — never from the incoming Host header.
 */
final class HomepageSeoResolver
{
    public const TITLE_MAX_LENGTH = 70;
    public const DESCRIPTION_MAX_LENGTH = 300;
    public const SOCIAL_TITLE_MAX_LENGTH = 95;
    public const SOCIAL_DESCRIPTION_MAX_LENGTH = 300;

    public const DEFAULT_TITLE = 'Testlig — Öğrenmek için ihtiyacın olan her şey burada';
    public const DEFAULT_DESCRIPTION = 'Dersler, etkinlikler, testler ve sana özel öneriler tek bir öğrenme alanında. Testlig ile öğrenmeye başla.';

    public function __construct(
        private readonly HomepageSeoSettingsRepository $settings,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function resolve(): ResolvedHomepageSeo
    {
        $row = $this->settings->findDefault();
        if (!$row instanceof HomepageSeoSettings) {
            return $this->resolveStored([], 0, false, null);
        }

        return $this->resolveStored(
            $row->getSeoConfig(),
            $row->getVersion(),
            true,
            $row->getUpdatedAt(),
        );
    }

    /**
     * @param array<array-key, mixed> $storedConfig
     */
    public function resolveStored(
        array $storedConfig,
        int $version,
        bool $hasSavedRecord,
        ?\DateTimeImmutable $updatedAt,
    ): ResolvedHomepageSeo {
        $stored = $this->sanitize($storedConfig);

        $title = '' !== $stored['title'] ? $stored['title'] : self::DEFAULT_TITLE;
        $description = '' !== $stored['description'] ? $stored['description'] : self::DEFAULT_DESCRIPTION;
        $socialTitle = '' !== $stored['social_title'] ? $stored['social_title'] : $title;
        $socialDescription = '' !== $stored['social_description'] ? $stored['social_description'] : $description;
        $image = HomepageSocialImageCatalog::find($stored['social_image']) ?? HomepageSocialImageCatalog::default();

        $pageUrl = $this->urlGenerator->generate('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return new ResolvedHomepageSeo(
            title: $title,
            description: $description,
            socialTitle: $socialTitle,
            socialDescription: $socialDescription,
            socialImage: $image,
            socialImageUrl: $this->absoluteBase($pageUrl).$image->path,
            pageUrl: $pageUrl,
            stored: $stored,
            version: $hasSavedRecord ? $version : 0,
            hasSavedRecord: $hasSavedRecord,
            updatedAt: $updatedAt,
        );
    }

    /**
     * @return array{title: string, description: string, social_title: string, social_description: string, social_image: string}
     */
    public static function emptyConfig(): array
    {
        return [
            'title' => '',
            'description' => '',
            'social_title' => '',
            'social_description' => '',
            'social_image' => HomepageSocialImageCatalog::DEFAULT_KEY,
        ];
    }

    /**
     * @param array<array-key, mixed> $storedConfig
     *
     * @return array{title: string, description: string, social_title: string, social_description: string, social_image: string}
     */
    private function sanitize(array $storedConfig): array
    {
        $clean = self::emptyConfig();

        $clean['title'] = $this->cleanText($storedConfig['title'] ?? null, self::TITLE_MAX_LENGTH);
        $clean['description'] = $this->cleanText($storedConfig['description'] ?? null, self::DESCRIPTION_MAX_LENGTH);
        $clean['social_title'] = $this->cleanText($storedConfig['social_title'] ?? null, self::SOCIAL_TITLE_MAX_LENGTH);
        $clean['social_description'] = $this->cleanText($storedConfig['social_description'] ?? null, self::SOCIAL_DESCRIPTION_MAX_LENGTH);

        $imageKey = $storedConfig['social_image'] ?? null;
        if (\is_string($imageKey) && null !== HomepageSocialImageCatalog::find($imageKey)) {
            $clean['social_image'] = $imageKey;
        }

        return $clean;
    }

    private function cleanText(mixed $value, int $maxLength): string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        $value = trim($value);
        if ('' === $value || mb_strlen($value) > $maxLength) {
            return '';
        }
        if (1 === preg_match('/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value)) {
            return '';
        }

        return $value;
    }

    /**
     * Scheme + authority of the generated homepage URL, so the sharing image
     * URL shares the canonical's trusted origin instead of the raw Host header.
     */
    private function absoluteBase(string $absoluteUrl): string
    {
        $parts = parse_url($absoluteUrl);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $base = $parts['scheme'].'://'.$parts['host'];
        if (isset($parts['port'])) {
            $base .= ':'.$parts['port'];
        }

        return $base;
    }
}
