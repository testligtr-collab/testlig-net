<?php

declare(strict_types=1);

namespace App\Seo;

/**
 * Authoritative registry of local images a SuperAdmin may pick as the homepage
 * social sharing image.
 *
 * Paths point at existing, anonymously served files under public/images so the
 * absolute sharing URL built from the application URL generator resolves
 * publicly. Dimensions are the real pixel sizes and are emitted as
 * og:image:width / og:image:height. No upload, remote fetch, or free URL entry
 * exists by design; the SEO record never merges with the hero slide setting.
 */
final class HomepageSocialImageCatalog
{
    public const KEY_WORLD_CLEAN = 'hero-world-clean';
    public const KEY_WORLD = 'hero-world';
    public const KEY_STUDENTS = 'hero-students';

    public const DEFAULT_KEY = self::KEY_WORLD_CLEAN;

    /**
     * @var list<HomepageSocialImageDefinition>|null
     */
    private static ?array $definitions = null;

    /**
     * @return list<HomepageSocialImageDefinition>
     */
    public static function all(): array
    {
        if (null !== self::$definitions) {
            return self::$definitions;
        }

        self::$definitions = [
            new HomepageSocialImageDefinition(
                key: self::KEY_WORLD_CLEAN,
                label: 'Öğrenme dünyası (sade)',
                path: '/images/homepage-preview/hero-world-clean.png',
                alt: 'Fen, matematik, Türkçe ve atölye alanlarından oluşan renkli öğrenme dünyası',
                width: 530,
                height: 312,
            ),
            new HomepageSocialImageDefinition(
                key: self::KEY_WORLD,
                label: 'Öğrenme dünyası (günlük öneri kartlı)',
                path: '/images/homepage-preview/hero-world.png',
                alt: 'Fen bilimleri, matematik, Türkçe ve atölye köşelerinden oluşan katlı öğrenme alanı illüstrasyonu',
                width: 530,
                height: 312,
            ),
            new HomepageSocialImageDefinition(
                key: self::KEY_STUDENTS,
                label: 'Birlikte çalışan öğrenciler',
                path: '/images/homepage-preview/hero-students.png',
                alt: 'Dizüstü bilgisayarla birlikte ders çalışan iki öğrenci illüstrasyonu',
                width: 580,
                height: 264,
            ),
        ];

        return self::$definitions;
    }

    public static function find(string $key): ?HomepageSocialImageDefinition
    {
        foreach (self::all() as $definition) {
            if ($definition->key === $key) {
                return $definition;
            }
        }

        return null;
    }

    public static function default(): HomepageSocialImageDefinition
    {
        return self::find(self::DEFAULT_KEY) ?? self::all()[0];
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
