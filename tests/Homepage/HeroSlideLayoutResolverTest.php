<?php

declare(strict_types=1);

namespace App\Tests\Homepage;

use App\Homepage\HomepageSectionItem;
use App\Homepage\ResolvedHomepageSections;
use App\Repository\HeroSlideLayoutRepository;
use App\Service\Homepage\HeroSlideLayoutResolver;
use App\Service\Homepage\HomepageSectionLayoutResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class HeroSlideLayoutResolverTest extends TestCase
{
    public function testNoRecordResolvesToEmptySlidesSoDefaultHeroApplies(): void
    {
        $resolver = $this->createResolver(['hero', 'siniflar', 'icerikler']);

        $resolved = $resolver->resolveStored([], 0, false, null);

        self::assertSame([], $resolved->slides);
        self::assertFalse($resolved->hasSavedRecord);
        self::assertFalse($resolved->isCustomActive());
        self::assertSame(0, $resolved->version);
    }

    public function testValidSlidesResolveWithServerGeneratedUrlsAndCatalogImages(): void
    {
        $resolver = $this->createResolver(['hero', 'siniflar', 'icerikler', 'haberler']);

        $resolved = $resolver->resolveStored([
            [
                'title' => 'Yeni dönem kayıtları başladı',
                'lead' => 'Sınıfını seç, öğrenmeye bugün başla.',
                'image' => 'hero-students',
                'button_target' => 'register',
                'button_label' => null,
            ],
            [
                'title' => 'Ders kataloğunu keşfet',
                'lead' => '',
                'image' => 'hero-world-clean',
                'button_target' => 'anchor-icerikler',
                'button_label' => 'Hemen göz at',
            ],
        ], 3, true, new \DateTimeImmutable('2026-12-03 08:00:00'));

        self::assertTrue($resolved->hasSavedRecord);
        self::assertTrue($resolved->isCustomActive());
        self::assertSame(3, $resolved->version);
        self::assertCount(2, $resolved->slides);

        $first = $resolved->slides[0];
        self::assertSame('Yeni dönem kayıtları başladı', $first->title);
        self::assertSame('/images/homepage-preview/hero-students.png', $first->imagePath);
        self::assertSame('Dizüstü bilgisayarla birlikte ders çalışan iki öğrenci illüstrasyonu', $first->imageAlt);
        self::assertSame(580, $first->imageWidth);
        self::assertSame(264, $first->imageHeight);
        self::assertSame('register', $first->buttonTargetKey);
        self::assertSame('Ücretsiz Başla', $first->buttonLabel);
        self::assertSame('/kayit', $first->buttonHref);
        self::assertNull($first->buttonLabelCustom);

        $second = $resolved->slides[1];
        self::assertSame('', $second->lead);
        self::assertSame('Hemen göz at', $second->buttonLabel);
        self::assertSame('Hemen göz at', $second->buttonLabelCustom);
        self::assertSame('#icerikler', $second->buttonHref);
    }

    public function testSlideWithoutButtonTargetRendersWithoutCallToAction(): void
    {
        $resolver = $this->createResolver(['hero']);

        $resolved = $resolver->resolveStored([
            [
                'title' => 'Sade duyuru',
                'lead' => 'Düğmesiz slayt.',
                'image' => 'hero-world',
                'button_target' => null,
                'button_label' => null,
            ],
        ], 1, true, null);

        self::assertCount(1, $resolved->slides);
        self::assertNull($resolved->slides[0]->buttonTargetKey);
        self::assertNull($resolved->slides[0]->buttonLabel);
        self::assertNull($resolved->slides[0]->buttonHref);
    }

    public function testButtonPointingAtHiddenHomepageSectionIsSuppressed(): void
    {
        // 'siniflar' is hidden through the homepage section layout: the anchor
        // button must disappear instead of producing a dead link.
        $resolver = $this->createResolver(['hero', 'icerikler', 'haberler']);

        $resolved = $resolver->resolveStored([
            [
                'title' => 'Sınıfını seç',
                'lead' => '',
                'image' => 'hero-world-clean',
                'button_target' => 'anchor-siniflar',
                'button_label' => null,
            ],
            [
                'title' => 'Haberler',
                'lead' => '',
                'image' => 'hero-world',
                'button_target' => 'anchor-haberler',
                'button_label' => null,
            ],
        ], 1, true, null);

        self::assertCount(2, $resolved->slides);
        self::assertNull($resolved->slides[0]->buttonTargetKey);
        self::assertNull($resolved->slides[0]->buttonHref);
        self::assertSame('anchor-haberler', $resolved->slides[1]->buttonTargetKey);
        self::assertSame('#haberler', $resolved->slides[1]->buttonHref);
    }

    /**
     * @param array<array-key, mixed> $stored
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('corruptConfigs')]
    public function testCorruptStoredConfigFallsBackToDefaultHero(array $stored): void
    {
        $resolver = $this->createResolver(['hero', 'siniflar', 'icerikler']);

        $resolved = $resolver->resolveStored($stored, 5, true, null);

        self::assertSame([], $resolved->slides);
        self::assertTrue($resolved->hasSavedRecord);
        self::assertFalse($resolved->isCustomActive());
        self::assertSame(5, $resolved->version);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function corruptConfigs(): iterable
    {
        yield 'empty list' => [[]];
        yield 'too many slides' => [[
            ['title' => 'Bir', 'lead' => '', 'image' => 'hero-world', 'button_target' => null, 'button_label' => null],
            ['title' => 'İki', 'lead' => '', 'image' => 'hero-world', 'button_target' => null, 'button_label' => null],
            ['title' => 'Üç', 'lead' => '', 'image' => 'hero-world', 'button_target' => null, 'button_label' => null],
            ['title' => 'Dört', 'lead' => '', 'image' => 'hero-world', 'button_target' => null, 'button_label' => null],
        ]];
        yield 'unknown image' => [[
            ['title' => 'Başlık', 'lead' => '', 'image' => 'https://example.com/x.png', 'button_target' => null, 'button_label' => null],
        ]];
        yield 'unknown button target' => [[
            ['title' => 'Başlık', 'lead' => '', 'image' => 'hero-world', 'button_target' => 'https://example.com', 'button_label' => null],
        ]];
        yield 'empty title' => [[
            ['title' => '   ', 'lead' => '', 'image' => 'hero-world', 'button_target' => null, 'button_label' => null],
        ]];
        yield 'non-array entry' => [['bozuk']];
        yield 'missing image key' => [[
            ['title' => 'Başlık', 'lead' => '', 'button_target' => null, 'button_label' => null],
        ]];
    }

    /**
     * @param list<string> $visibleSectionKeys
     */
    private function createResolver(array $visibleSectionKeys): HeroSlideLayoutResolver
    {
        $layouts = $this->createMock(HeroSlideLayoutRepository::class);

        $visible = [];
        foreach ($visibleSectionKeys as $index => $key) {
            $visible[] = new HomepageSectionItem(
                key: $key,
                domId: 'hero' === $key ? null : $key,
                title: $key,
                description: $key,
                position: $index + 1,
                visible: true,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: null,
            );
        }
        $sections = new ResolvedHomepageSections(
            sections: $visible,
            visibleSections: $visible,
            version: 0,
            hasCustomLayout: false,
            updatedAt: null,
        );
        $sectionResolver = $this->createMock(HomepageSectionLayoutResolver::class);
        $sectionResolver->method('resolve')->willReturn($sections);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $name): string => match ($name) {
                'app_register' => '/kayit',
                'app_public_catalog' => '/dersler',
                'app_news_index' => '/haberler',
                'app_blog_index' => '/blog',
                'app_public_qna_index' => '/soru-cevap',
                default => '/'.$name,
            },
        );

        return new HeroSlideLayoutResolver($layouts, $sectionResolver, $urlGenerator);
    }
}
