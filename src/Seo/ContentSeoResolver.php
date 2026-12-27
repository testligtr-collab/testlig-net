<?php

declare(strict_types=1);

namespace App\Seo;

/**
 * Resolves per-content search and Open Graph metadata.
 *
 * Empty overrides fall back field-by-field: Open Graph first uses its own
 * override, then the resolved search field, then the surface default.
 */
final class ContentSeoResolver
{
    public function resolve(
        string $defaultTitle,
        string $defaultDescription,
        string $defaultOgTitle,
        string $defaultOgDescription,
        ?string $seoTitle,
        ?string $seoDescription,
        ?string $ogTitle,
        ?string $ogDescription,
    ): ResolvedContentSeo {
        $title = $this->nonEmpty($seoTitle) ?? $defaultTitle;
        $description = $this->nonEmpty($seoDescription) ?? $defaultDescription;

        return new ResolvedContentSeo(
            title: $title,
            description: $description,
            ogTitle: $this->nonEmpty($ogTitle) ?? ($this->nonEmpty($seoTitle) ?? $defaultOgTitle),
            ogDescription: $this->nonEmpty($ogDescription) ?? ($this->nonEmpty($seoDescription) ?? $defaultOgDescription),
        );
    }

    private function nonEmpty(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }
        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
