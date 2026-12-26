<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * Authoritative registry of local images a SuperAdmin may pick for hero slides.
 *
 * Paths point at existing files under public/images/homepage-preview; dimensions are
 * the real pixel sizes so templates can reserve layout space and avoid first-paint
 * shifts. No upload, remote fetch, or free path entry exists by design.
 */
final class HeroImageCatalog
{
    public const KEY_WORLD_CLEAN = 'hero-world-clean';
    public const KEY_WORLD = 'hero-world';
    public const KEY_STUDENTS = 'hero-students';
    public const KEY_TESTLIG_TEAM = 'hero-testlig-ekip';

    /**
     * @var list<HeroImageDefinition>|null
     */
    private static ?array $definitions = null;

    /**
     * @return list<HeroImageDefinition>
     */
    public static function all(): array
    {
        if (null !== self::$definitions) {
            return self::$definitions;
        }

        self::$definitions = [
            new HeroImageDefinition(
                key: self::KEY_WORLD_CLEAN,
                label: 'Öğrenme dünyası (sade)',
                path: '/images/homepage-preview/hero-world-clean.png',
                alt: 'Fen, matematik, Türkçe ve atölye alanlarından oluşan renkli öğrenme dünyası',
                width: 530,
                height: 312,
            ),
            new HeroImageDefinition(
                key: self::KEY_WORLD,
                label: 'Öğrenme dünyası (günlük öneri kartlı)',
                path: '/images/homepage-preview/hero-world.png',
                alt: 'Fen bilimleri, matematik, Türkçe ve atölye köşelerinden oluşan katlı öğrenme alanı illüstrasyonu',
                width: 530,
                height: 312,
            ),
            new HeroImageDefinition(
                key: self::KEY_STUDENTS,
                label: 'Birlikte çalışan öğrenciler',
                path: '/images/homepage-preview/hero-students.png',
                alt: 'Dizüstü bilgisayarla birlikte ders çalışan iki öğrenci illüstrasyonu',
                width: 580,
                height: 264,
            ),
            new HeroImageDefinition(
                key: self::KEY_TESTLIG_TEAM,
                label: 'Testlig öğrenim ekibi',
                path: '/images/homepage/v3/hero-ekip.webp',
                alt: 'Öğrenciler, veliler, öğretmenler, okul yöneticisi ve yardım asistanı Tigi bir arada',
                width: 1600,
                height: 900,
            ),
        ];

        return self::$definitions;
    }

    public static function find(string $key): ?HeroImageDefinition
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
