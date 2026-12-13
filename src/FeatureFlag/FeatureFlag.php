<?php

declare(strict_types=1);

namespace App\FeatureFlag;

/**
 * M32 feature flags: the code defines which public modules can be switched off, the single
 * platform_settings row only stores their on/off state. Every flag defaults to ON.
 *
 * Adding a case here is the only code change needed to make a new module switchable; the
 * admin card, snapshot, audit metadata and the kernel.controller gate all iterate this enum.
 */
enum FeatureFlag: string
{
    case Registration = 'registration';
    case TeacherApplication = 'teacher_application';
    case InstitutionApplication = 'institution_application';
    case PublicQna = 'public_qna';
    case News = 'news';

    public function label(): string
    {
        return match ($this) {
            self::Registration => 'Yeni kayıtlar',
            self::TeacherApplication => 'Öğretmen başvuruları',
            self::InstitutionApplication => 'Kurum başvuruları',
            self::PublicQna => 'Herkese açık Soru-Cevap',
            self::News => 'Haberler ve blog',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Registration => 'Kapalıyken yeni hesap oluşturma sayfaları (/kayit) bilgi sayfası gösterir. E-posta doğrulama ve giriş çalışmaya devam eder.',
            self::TeacherApplication => 'Kapalıyken öğretmen başvuru sayfası (/basvuru/ogretmen) bilgi sayfası gösterir; yeni başvuru alınmaz.',
            self::InstitutionApplication => 'Kapalıyken kurum başvuru sayfası (/basvuru/kurum) bilgi sayfası gösterir; yeni başvuru alınmaz.',
            self::PublicQna => 'Kapalıyken herkese açık Soru-Cevap sayfaları (/soru-cevap) bulunamadı yanıtı verir ve bağlantıları gizlenir.',
            self::News => 'Kapalıyken haberler (/haberler) ve blog (/blog) sayfaları bulunamadı yanıtı verir; menü, alt bilgi ve site haritasından kalkar.',
        };
    }

    /**
     * Whether a closed module answers with the shared information page (true) or with a plain 404 (false).
     */
    public function showsInformationPage(): bool
    {
        return match ($this) {
            self::Registration, self::TeacherApplication, self::InstitutionApplication => true,
            self::PublicQna, self::News => false,
        };
    }

    public function closedTitle(): string
    {
        return match ($this) {
            self::Registration => 'Yeni kayıtlar geçici olarak kapalı',
            self::TeacherApplication => 'Öğretmen başvuruları geçici olarak kapalı',
            self::InstitutionApplication => 'Kurum başvuruları geçici olarak kapalı',
            self::PublicQna => 'Soru-Cevap geçici olarak kapalı',
            self::News => 'Haberler geçici olarak kapalı',
        };
    }

    public function closedMessage(): string
    {
        return match ($this) {
            self::Registration => 'Şu anda yeni hesap oluşturulamıyor. Hesabınız varsa giriş yapabilirsiniz; lütfen daha sonra tekrar deneyin.',
            self::TeacherApplication => 'Şu anda yeni öğretmen başvurusu alınmıyor. Lütfen daha sonra tekrar deneyin.',
            self::InstitutionApplication => 'Şu anda yeni kurum başvurusu alınmıyor. Lütfen daha sonra tekrar deneyin.',
            self::PublicQna, self::News => 'Bu bölüm şu anda kullanılamıyor.',
        };
    }

    /**
     * Route names that this flag governs for link hiding in navigation, footer and CTAs.
     * Out-of-scope routes (email check, verification resend, login, invitations) are never listed.
     *
     * @return list<string>
     */
    public function routes(): array
    {
        return match ($this) {
            self::Registration => ['app_register', 'app_register_flow'],
            self::TeacherApplication => ['app_teacher_application'],
            self::InstitutionApplication => ['app_institution_application'],
            self::PublicQna => ['app_public_qna_index', 'app_public_qna_show'],
            self::News => ['app_news_index', 'app_news_show', 'app_blog_index', 'app_blog_show'],
        };
    }

    public static function forRoute(?string $route): ?self
    {
        if (null === $route || '' === $route) {
            return null;
        }
        foreach (self::cases() as $flag) {
            if (\in_array($route, $flag->routes(), true)) {
                return $flag;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_map(static fn (self $flag): string => $flag->value, self::cases());
    }
}
