<?php

declare(strict_types=1);

namespace App\Navigation;

use Symfony\Component\Uid\Uuid;

/**
 * Resolved runtime state of one catalog-registered menu or footer item, or of one managed
 * CMS page placed into an editable group. Page entries carry no catalog definition; their
 * label and visitor URL always resolve from the live SitePage record, and they are only
 * effectively visible while that page is published.
 */
final class MenuFooterResolvedItem
{
    public function __construct(
        public readonly ?MenuFooterItemDefinition $definition,
        public readonly int $position,
        public readonly bool $configuredVisible,
        public readonly bool $effectiveVisible,
        public readonly bool $suppressedByHiddenHomeSection,
        public readonly ?Uuid $pageId = null,
        public readonly ?string $pageTitle = null,
        public readonly ?string $pageSlug = null,
        public readonly bool $pagePublished = false,
        public readonly bool $pageMissing = false,
    ) {
    }

    public function isPageItem(): bool
    {
        return null !== $this->pageId;
    }

    /**
     * Stored layout key of this entry: the catalog key, or "page:<uuid>" for page entries.
     */
    public function itemKey(): string
    {
        if (null !== $this->pageId) {
            return MenuFooterCatalog::pageKey($this->pageId);
        }

        return $this->definition?->key ?? '';
    }

    /**
     * Visitor path for page entries ("/sayfalar/{slug}"); null for catalog items, whose
     * targets always resolve from their named route and optional fragment.
     */
    public function pagePath(): ?string
    {
        if (!$this->isPageItem() || null === $this->pageSlug || '' === $this->pageSlug) {
            return null;
        }

        return '/sayfalar/'.$this->pageSlug;
    }

    /**
     * Page entries follow their group's shell presence; catalog items use their registered
     * shell list.
     */
    public function appliesToShell(string $shell): bool
    {
        if ($this->isPageItem()) {
            return true;
        }

        return $this->definition?->appliesToShell($shell) ?? false;
    }
}
