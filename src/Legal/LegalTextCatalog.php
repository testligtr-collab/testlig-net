<?php

declare(strict_types=1);

namespace App\Legal;

/**
 * Legal pages whose text the super admin can replace from "Sayfalar" without a deploy.
 *
 * Each legal route keeps its URL. When a published site page with the matching
 * `hukuk-*` slug exists, its text is shown; otherwise the template in code is the fallback.
 */
final class LegalTextCatalog
{
    public const SLUG_PREFIX = 'hukuk-';

    /** @var array<string, array{title: string, route: string, template: string}> */
    private const ITEMS = [
        'gizlilik' => ['title' => 'Gizlilik ve Kişisel Verilerin Korunması', 'route' => 'app_legal_privacy', 'template' => 'legal/privacy.html.twig'],
        'kullanim-kosullari' => ['title' => 'Kullanım Koşulları', 'route' => 'app_legal_terms', 'template' => 'legal/terms.html.twig'],
        'cerez-politikasi' => ['title' => 'Çerez Politikası', 'route' => 'app_legal_cookies', 'template' => 'legal/cookies.html.twig'],
        'cocuk-ve-veli-bilgilendirmesi' => ['title' => 'Çocuklar ve Veliler İçin Bilgilendirme', 'route' => 'app_legal_children', 'template' => 'legal/children.html.twig'],
        'icerik-lisans-kosullari' => ['title' => 'İçerik Lisans Koşulları', 'route' => 'app_legal_content_license', 'template' => 'legal/content_license.html.twig'],
    ];

    /**
     * @return array<string, array{title: string, route: string, template: string}>
     */
    public static function all(): array
    {
        return self::ITEMS;
    }

    /**
     * @return array{title: string, route: string, template: string}|null
     */
    public static function find(string $key): ?array
    {
        return self::ITEMS[$key] ?? null;
    }

    public static function slugFor(string $key): string
    {
        return self::SLUG_PREFIX.$key;
    }

    public static function keyForSlug(string $slug): ?string
    {
        if (!str_starts_with($slug, self::SLUG_PREFIX)) {
            return null;
        }
        $key = substr($slug, \strlen(self::SLUG_PREFIX));

        return isset(self::ITEMS[$key]) ? $key : null;
    }
}
