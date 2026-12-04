<?php

declare(strict_types=1);

namespace App\Service\Contact;

use App\Contact\ResolvedContactSupport;
use App\Entity\ContactSupportSettings;
use App\Entity\SitePage;
use App\Enum\SitePageStatus;
use App\Repository\ContactSupportSettingsRepository;
use App\Repository\SitePageRepository;
use App\Service\EmailNormalizer;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Resolves the public contact/support channels from the persisted record.
 *
 * Corrupt or over-length values are ignored per field. A help page id that is
 * no longer published resolves without a help link so the next anonymous
 * request never exposes a dead destination.
 */
final class ContactSupportResolver
{
    public const DESCRIPTION_MAX_LENGTH = 500;

    public function __construct(
        private readonly ContactSupportSettingsRepository $settings,
        private readonly SitePageRepository $pages,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly EmailNormalizer $emailNormalizer,
    ) {
    }

    public function resolve(): ResolvedContactSupport
    {
        $row = $this->settings->findDefault();
        if (!$row instanceof ContactSupportSettings) {
            return $this->resolveStored([], 0, false, null);
        }

        return $this->resolveStored(
            $row->getContactConfig(),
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
    ): ResolvedContactSupport {
        $stored = $this->sanitize($storedConfig);
        $helpUrl = null;
        $helpTitle = null;

        if ('' !== $stored['help_page_id']) {
            try {
                $pageId = Uuid::fromString($stored['help_page_id']);
            } catch (\InvalidArgumentException) {
                $pageId = null;
            }
            if ($pageId instanceof Uuid) {
                $page = $this->pages->findOneById($pageId);
                if ($page instanceof SitePage && SitePageStatus::Published === $page->getStatus()) {
                    $helpUrl = $this->urlGenerator->generate('app_public_page_show', ['slug' => $page->getSlug()]);
                    $helpTitle = $page->getTitle();
                }
            }
        }

        return new ResolvedContactSupport(
            supportEmail: $stored['support_email'],
            description: $stored['description'],
            helpPageUrl: $helpUrl,
            helpPageTitle: $helpTitle,
            stored: $stored,
            version: $hasSavedRecord ? $version : 0,
            hasSavedRecord: $hasSavedRecord,
            updatedAt: $updatedAt,
        );
    }

    /**
     * @return array{support_email: string, description: string, help_page_id: string}
     */
    public static function emptyConfig(): array
    {
        return [
            'support_email' => '',
            'description' => '',
            'help_page_id' => '',
        ];
    }

    /**
     * @param array<array-key, mixed> $storedConfig
     *
     * @return array{support_email: string, description: string, help_page_id: string}
     */
    private function sanitize(array $storedConfig): array
    {
        $clean = self::emptyConfig();
        $clean['support_email'] = $this->cleanEmail($storedConfig['support_email'] ?? null);
        $clean['description'] = $this->cleanText($storedConfig['description'] ?? null, self::DESCRIPTION_MAX_LENGTH);
        $clean['help_page_id'] = $this->cleanHelpPageId($storedConfig['help_page_id'] ?? null);

        return $clean;
    }

    private function cleanEmail(mixed $value): string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        $value = trim($value);
        if ('' === $value || !$this->isSingleAddressCandidate($value)) {
            return '';
        }

        try {
            return $this->emailNormalizer->normalize($value);
        } catch (\InvalidArgumentException) {
            return '';
        }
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

    private function cleanHelpPageId(mixed $value): string
    {
        if (!\is_string($value)) {
            return '';
        }

        $value = trim($value);
        if ('' === $value) {
            return '';
        }

        try {
            return Uuid::fromString($value)->toRfc4122();
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    private function isSingleAddressCandidate(string $value): bool
    {
        if (1 === preg_match('/[\s,;<>"\'\\\\?#&]|mailto:|:\/\//i', $value)) {
            return false;
        }

        return true;
    }
}
