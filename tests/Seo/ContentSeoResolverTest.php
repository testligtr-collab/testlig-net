<?php

declare(strict_types=1);

namespace App\Tests\Seo;

use App\Seo\ContentSeoResolver;
use PHPUnit\Framework\TestCase;

final class ContentSeoResolverTest extends TestCase
{
    public function testEmptyOverridesKeepSurfaceDefaults(): void
    {
        $resolved = (new ContentSeoResolver())->resolve(
            'Haber — Testlig',
            'Özet',
            'Haber — Testlig',
            'Özet',
            null,
            '  ',
            null,
            null,
        );

        self::assertSame('Haber — Testlig', $resolved->title);
        self::assertSame('Özet', $resolved->description);
        self::assertSame('Haber — Testlig', $resolved->ogTitle);
        self::assertSame('Özet', $resolved->ogDescription);
    }

    public function testSearchOverridesFeedOpenGraphUntilOgFieldsAreSet(): void
    {
        $resolver = new ContentSeoResolver();
        $searchOnly = $resolver->resolve(
            'Haber — Testlig',
            'Özet',
            'Haber — Testlig',
            'Özet',
            'Özel arama',
            'Özel açıklama',
            null,
            null,
        );
        self::assertSame('Özel arama', $searchOnly->title);
        self::assertSame('Özel açıklama', $searchOnly->description);
        self::assertSame('Özel arama', $searchOnly->ogTitle);
        self::assertSame('Özel açıklama', $searchOnly->ogDescription);

        $separateOg = $resolver->resolve(
            'Haber — Testlig',
            'Özet',
            'Haber — Testlig',
            'Özet',
            'Özel arama',
            'Özel açıklama',
            'Paylaşım başlığı',
            'Paylaşım açıklaması',
        );
        self::assertSame('Özel arama', $separateOg->title);
        self::assertSame('Paylaşım başlığı', $separateOg->ogTitle);
        self::assertSame('Paylaşım açıklaması', $separateOg->ogDescription);
    }
}
