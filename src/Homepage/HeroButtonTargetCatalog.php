<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * Authoritative registry of internal destinations a hero slide button may use.
 *
 * Free URLs, external targets, and template paths are intentionally unsupported.
 * Targets whose fragment points at a homepage section that {@see HomepageSectionCatalog}
 * allows hiding declare that section key so resolution can suppress dead links.
 */
final class HeroButtonTargetCatalog
{
    /**
     * @var list<HeroButtonTargetDefinition>|null
     */
    private static ?array $definitions = null;

    /**
     * @return list<HeroButtonTargetDefinition>
     */
    public static function all(): array
    {
        if (null !== self::$definitions) {
            return self::$definitions;
        }

        self::$definitions = [
            new HeroButtonTargetDefinition(
                key: 'register',
                label: 'Ücretsiz Başla',
                route: 'app_register',
            ),
            new HeroButtonTargetDefinition(
                key: 'catalog',
                label: 'Dersleri Keşfet',
                route: 'app_public_catalog',
            ),
            new HeroButtonTargetDefinition(
                key: 'news',
                label: 'Haberleri Gör',
                route: 'app_news_index',
            ),
            new HeroButtonTargetDefinition(
                key: 'blog',
                label: 'Blog Yazılarını Oku',
                route: 'app_blog_index',
            ),
            new HeroButtonTargetDefinition(
                key: 'qna',
                label: 'Soruları İncele',
                route: 'app_public_qna_index',
            ),
            new HeroButtonTargetDefinition(
                key: 'anchor-icerikler',
                label: 'İçerikleri Keşfet',
                fragment: 'icerikler',
            ),
            new HeroButtonTargetDefinition(
                key: 'anchor-siniflar',
                label: 'Sınıfları Gör',
                fragment: 'siniflar',
                sectionKey: 'siniflar',
            ),
            new HeroButtonTargetDefinition(
                key: 'anchor-seviyeler',
                label: 'Seviyeleri Gör',
                fragment: 'seviyeler',
                sectionKey: 'seviyeler',
            ),
            new HeroButtonTargetDefinition(
                key: 'anchor-haberler',
                label: 'Haberlere Git',
                fragment: 'haberler',
                sectionKey: 'haberler',
            ),
            new HeroButtonTargetDefinition(
                key: 'anchor-ogretmenler',
                label: 'Öğretmenler ve Veliler',
                fragment: 'ogretmenler',
            ),
            new HeroButtonTargetDefinition(
                key: 'anchor-kurumlar',
                label: 'Kurumlar İçin',
                fragment: 'kurumlar',
            ),
            new HeroButtonTargetDefinition(
                key: 'anchor-her-ekran',
                label: 'Her Ekranda Dene',
                fragment: 'her-ekran',
            ),
        ];

        return self::$definitions;
    }

    public static function find(string $key): ?HeroButtonTargetDefinition
    {
        foreach (self::all() as $definition) {
            if ($definition->key === $key) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        $keys = [];
        foreach (self::all() as $definition) {
            $keys[] = $definition->key;
        }

        return $keys;
    }
}
