<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Entity\HeroSlideLayout;
use App\Homepage\HeroButtonTargetCatalog;
use App\Homepage\HeroImageCatalog;
use App\Homepage\HeroSlide;
use App\Homepage\ResolvedHeroSlides;
use App\Repository\HeroSlideLayoutRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Resolves the managed hero slides from persisted config or falls back to the
 * code-defined default hero (empty slide list).
 *
 * Stored data is re-validated on every read: unknown image or button-target keys,
 * malformed entries, or an out-of-range slide count discard the whole record so a
 * corrupt setting can never break the public homepage. A button whose fragment
 * target section is currently hidden through the homepage section layout is
 * suppressed instead of producing a dead link.
 */
final class HeroSlideLayoutResolver
{
    public const MAX_SLIDES = 3;
    public const TITLE_MAX_LENGTH = 90;
    public const LEAD_MAX_LENGTH = 200;
    public const BUTTON_LABEL_MAX_LENGTH = 40;

    public function __construct(
        private readonly HeroSlideLayoutRepository $layouts,
        private readonly HomepageSectionLayoutResolver $sectionLayoutResolver,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function resolve(): ResolvedHeroSlides
    {
        $row = $this->layouts->findDefault();
        if (!$row instanceof HeroSlideLayout) {
            return new ResolvedHeroSlides([], 0, false, null);
        }

        return $this->resolveStored(
            $row->getSlidesConfig(),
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
    ): ResolvedHeroSlides {
        if (!$hasSavedRecord) {
            return new ResolvedHeroSlides([], $version, false, $updatedAt);
        }

        $slides = $this->sanitize($storedConfig);
        if (null === $slides) {
            return new ResolvedHeroSlides([], $version, true, $updatedAt);
        }

        return new ResolvedHeroSlides($slides, $version, true, $updatedAt);
    }

    /**
     * @param array<array-key, mixed> $storedConfig
     *
     * @return list<HeroSlide>|null null when the stored config is not fully valid
     */
    private function sanitize(array $storedConfig): ?array
    {
        if (!array_is_list($storedConfig) || [] === $storedConfig || \count($storedConfig) > self::MAX_SLIDES) {
            return null;
        }

        $visibleSectionKeys = [];
        foreach ($this->sectionLayoutResolver->resolve()->visibleSections as $section) {
            $visibleSectionKeys[$section->key] = true;
        }

        $slides = [];
        foreach ($storedConfig as $entry) {
            if (!\is_array($entry)) {
                return null;
            }

            $title = $entry['title'] ?? null;
            $lead = $entry['lead'] ?? '';
            $imageKey = $entry['image'] ?? null;
            $buttonTargetKey = $entry['button_target'] ?? null;
            $buttonLabel = $entry['button_label'] ?? null;

            if (!\is_string($title) || '' === trim($title) || mb_strlen($title) > self::TITLE_MAX_LENGTH) {
                return null;
            }
            if (!\is_string($lead) || mb_strlen($lead) > self::LEAD_MAX_LENGTH) {
                return null;
            }
            if (!\is_string($imageKey)) {
                return null;
            }
            $image = HeroImageCatalog::find($imageKey);
            if (null === $image) {
                return null;
            }
            if (null !== $buttonLabel && (!\is_string($buttonLabel) || mb_strlen($buttonLabel) > self::BUTTON_LABEL_MAX_LENGTH)) {
                return null;
            }

            $buttonHref = null;
            $resolvedLabel = null;
            $resolvedTargetKey = null;
            if (null !== $buttonTargetKey) {
                if (!\is_string($buttonTargetKey)) {
                    return null;
                }
                $target = HeroButtonTargetCatalog::find($buttonTargetKey);
                if (null === $target) {
                    return null;
                }
                $suppressed = null !== $target->sectionKey && !isset($visibleSectionKeys[$target->sectionKey]);
                if (!$suppressed) {
                    $resolvedTargetKey = $target->key;
                    $resolvedLabel = (\is_string($buttonLabel) && '' !== trim($buttonLabel)) ? trim($buttonLabel) : $target->label;
                    $buttonHref = null !== $target->route
                        ? $this->urlGenerator->generate($target->route)
                        : '#'.$target->fragment;
                }
            }

            $slides[] = new HeroSlide(
                title: trim($title),
                lead: trim($lead),
                imageKey: $image->key,
                imagePath: $image->path,
                imageAlt: $image->resolvedAlt(),
                imageWidth: $image->width,
                imageHeight: $image->height,
                buttonTargetKey: $resolvedTargetKey,
                buttonLabel: $resolvedLabel,
                buttonHref: $buttonHref,
                buttonLabelCustom: (\is_string($buttonLabel) && '' !== trim($buttonLabel)) ? trim($buttonLabel) : null,
            );
        }

        return $slides;
    }
}
