<?php

declare(strict_types=1);

namespace App\Tests\Homepage;

use App\Repository\HomepageSeoSettingsRepository;
use App\Service\Homepage\HomepageSeoResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class HomepageSeoResolverTest extends TestCase
{
    public function testDefaultsWithoutRecordAndSocialFallbackToSearchFields(): void
    {
        $resolved = $this->createResolver()->resolveStored([], 0, false, null);

        self::assertSame(HomepageSeoResolver::DEFAULT_TITLE, $resolved->title);
        self::assertSame(HomepageSeoResolver::DEFAULT_DESCRIPTION, $resolved->description);
        self::assertSame($resolved->title, $resolved->socialTitle);
        self::assertSame($resolved->description, $resolved->socialDescription);
        self::assertSame('hero-world-clean', $resolved->socialImage->key);
        self::assertSame('http://localhost/', $resolved->pageUrl);
        self::assertSame('http://localhost/images/homepage-preview/hero-world-clean.png', $resolved->socialImageUrl);
        self::assertFalse($resolved->hasSavedRecord);
        self::assertFalse($resolved->isCustomActive());
        self::assertSame(0, $resolved->version);
    }

    public function testPartialRecordFallsBackPerField(): void
    {
        $resolved = $this->createResolver()->resolveStored([
            'title' => 'Özel arama başlığı',
            'description' => '',
            'social_title' => '',
            'social_description' => '',
            'social_image' => 'hero-students',
        ], 3, true, new \DateTimeImmutable('2026-12-03 10:00:00'));

        self::assertSame('Özel arama başlığı', $resolved->title);
        self::assertSame(HomepageSeoResolver::DEFAULT_DESCRIPTION, $resolved->description);
        // Empty social fields are fed by the resolved search fields, not the raw defaults alone.
        self::assertSame('Özel arama başlığı', $resolved->socialTitle);
        self::assertSame(HomepageSeoResolver::DEFAULT_DESCRIPTION, $resolved->socialDescription);
        self::assertSame('hero-students', $resolved->socialImage->key);
        self::assertSame(580, $resolved->socialImage->width);
        self::assertSame('http://localhost/images/homepage-preview/hero-students.png', $resolved->socialImageUrl);
        self::assertTrue($resolved->hasSavedRecord);
        self::assertTrue($resolved->isCustomActive());
        self::assertSame(3, $resolved->version);
        self::assertSame('Özel arama başlığı', $resolved->stored['title']);
    }

    public function testFullyCustomRecordWinsEverywhere(): void
    {
        $resolved = $this->createResolver()->resolveStored([
            'title' => 'Arama başlığı',
            'description' => 'Arama açıklaması',
            'social_title' => 'Paylaşım başlığı',
            'social_description' => 'Paylaşım açıklaması',
            'social_image' => 'hero-world',
        ], 1, true, null);

        self::assertSame('Arama başlığı', $resolved->title);
        self::assertSame('Arama açıklaması', $resolved->description);
        self::assertSame('Paylaşım başlığı', $resolved->socialTitle);
        self::assertSame('Paylaşım açıklaması', $resolved->socialDescription);
        self::assertSame('hero-world', $resolved->socialImage->key);
    }

    public function testCorruptStoredValuesFallBackSafelyPerField(): void
    {
        $resolved = $this->createResolver()->resolveStored([
            'title' => '<script>alert(1)</script>',
            'description' => str_repeat('a', HomepageSeoResolver::DESCRIPTION_MAX_LENGTH + 1),
            'social_title' => 42,
            'social_description' => ['nested'],
            'social_image' => 'unknown-image-key',
        ], 9, true, null);

        self::assertSame(HomepageSeoResolver::DEFAULT_TITLE, $resolved->title);
        self::assertSame(HomepageSeoResolver::DEFAULT_DESCRIPTION, $resolved->description);
        self::assertSame(HomepageSeoResolver::DEFAULT_TITLE, $resolved->socialTitle);
        self::assertSame(HomepageSeoResolver::DEFAULT_DESCRIPTION, $resolved->socialDescription);
        self::assertSame('hero-world-clean', $resolved->socialImage->key);
        // The record still exists, so the admin screen reports a saved state.
        self::assertTrue($resolved->hasSavedRecord);
        self::assertSame(9, $resolved->version);
    }

    public function testWhitespaceOnlyValuesAreTreatedAsEmpty(): void
    {
        $resolved = $this->createResolver()->resolveStored([
            'title' => '   ',
            'description' => " \n ",
            'social_title' => '  Paylaşım  ',
            'social_description' => '',
            'social_image' => '',
        ], 1, true, null);

        self::assertSame(HomepageSeoResolver::DEFAULT_TITLE, $resolved->title);
        self::assertSame(HomepageSeoResolver::DEFAULT_DESCRIPTION, $resolved->description);
        self::assertSame('Paylaşım', $resolved->socialTitle);
        self::assertSame('hero-world-clean', $resolved->socialImage->key);
    }

    private function createResolver(): HomepageSeoResolver
    {
        $repository = $this->createMock(HomepageSeoSettingsRepository::class);
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('http://localhost/');

        return new HomepageSeoResolver($repository, $urlGenerator);
    }
}
