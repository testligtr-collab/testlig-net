<?php

declare(strict_types=1);

namespace App\FeatureFlag;

/**
 * M32 feature flags: the code defines which public modules can be switched off, the single
 * platform_settings row only stores their on/off state. Public modules default to ON.
 * Bot protection and high school (9–12, TYT/AYT) default to OFF.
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
    case BotProtection = 'bot_protection';
    case HighSchool = 'high_school';
    case InteractiveCatalog = 'interactive_catalog';
    case GuestExam = 'guest_exam';
    case CodeExam = 'code_exam';
    case GoogleSignup = 'google_signup';
    case MicrosoftSignup = 'microsoft_signup';

    public function label(): string
    {
        return match ($this) {
            self::Registration => 'Yeni kayıtlar',
            self::TeacherApplication => 'Öğretmen başvuruları',
            self::InstitutionApplication => 'Kurum başvuruları',
            self::PublicQna => 'Herkese açık Soru-Cevap',
            self::News => 'Haberler ve blog',
            self::BotProtection => 'Robot doğrulaması',
            self::HighSchool => 'Lise (9–12, TYT/AYT)',
            self::InteractiveCatalog => 'Oyunlar ve simülasyonlar',
            self::GuestExam => 'Misafir denemesi',
            self::CodeExam => 'Kodla sınav girişi',
            self::GoogleSignup => 'Google ile kayıt',
            self::MicrosoftSignup => 'Hotmail/Outlook ile kayıt',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Registration => 'Kapalıyken kayıt sayfaları yerine bilgi sayfası gösterilir. E-posta doğrulama ve giriş çalışmaya devam eder.',
            self::TeacherApplication => 'Kapalıyken öğretmen başvuru sayfası yerine bilgi sayfası gösterilir; yeni başvuru alınmaz.',
            self::InstitutionApplication => 'Kapalıyken kurum başvuru sayfası yerine bilgi sayfası gösterilir; yeni başvuru alınmaz.',
            self::PublicQna => 'Kapalıyken herkese açık Soru-Cevap sayfaları açılmaz ve bağlantıları gizlenir.',
            self::News => 'Kapalıyken haber ve blog sayfaları açılmaz; menüden, sayfa altından ve site haritasından kalkar.',
            self::BotProtection => 'Açıkken kayıt, başvuru, parola ve destek formları Cloudflare Turnstile ister. Varsayılan kapalıdır; anahtar kaydı ve test olmadan açılamaz.',
            self::HighSchool => 'Kapalıyken öğrenci sınıf seçiminde 9–12. sınıflar "yakında" olarak görünür ve seçilemez; sınıf rafında, katalogda ve menüde lise görünmez. Öğretmen formunda lise ve TYT/AYT her zaman seçilebilir. Varsayılan kapalıdır.',
            self::InteractiveCatalog => 'Kapalıyken öğrenci ve misafir oyun/simülasyon katalogları, oynatıcı ve sonuç kaydı açılmaz. Yönetim ekranları etkilenmez. Geliştirmede varsayılan açık, üretimde varsayılan kapalıdır.',
            self::GuestExam => 'Açıkken hesabı olmayan ziyaretçi ücretsiz erişimli platform testlerini çözüp puanını görebilir; kaydolunca deneme hesabına eklenir. Doğru cevaplar ve çözümler yalnız kayıttan sonra görünür. Varsayılan kapalıdır.',
            self::GoogleSignup => 'Açıkken Testlig hesabı olmayan kişi Google hesabıyla kaydolabilir: e-posta Google’dan doğrulanmış gelir, kişi hesap türünü seçip koşulları onaylar. Google ile giriş açık ve bağlantı kurulu olmalıdır. Yönetici rolleri bu yolla açılamaz. Varsayılan kapalıdır.',
            self::MicrosoftSignup => 'Açıkken Testlig hesabı olmayan kişi kişisel Microsoft hesabıyla (Hotmail/Outlook/Live) kaydolabilir; hesap türünü seçip koşulları onaylar. Hotmail/Outlook ile giriş açık ve bağlantı kurulu olmalıdır. Yönetici rolleri bu yolla açılamaz. Varsayılan kapalıdır.',
            self::CodeExam => 'Açıkken öğretmen, tümü çoktan seçmeli bir sınıf testi için kısa bir kod verebilir; hesabı olmayan öğrenci kodu ve adını yazıp testi çözer, öğretmen sonucu adıyla görür. Doğru cevaplar öğrenciye gösterilmez. Varsayılan kapalıdır.',
        };
    }

    /**
     * Whether a closed module answers with the shared information page (true) or with a plain 404 (false).
     */
    public function showsInformationPage(): bool
    {
        return match ($this) {
            self::Registration, self::TeacherApplication, self::InstitutionApplication => true,
            self::PublicQna, self::News, self::BotProtection, self::HighSchool, self::InteractiveCatalog, self::GuestExam, self::CodeExam, self::GoogleSignup, self::MicrosoftSignup => false,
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
            self::BotProtection => 'Robot doğrulaması kapalı',
            self::HighSchool => 'Lise içerikleri yakında',
            self::InteractiveCatalog => 'Oyunlar ve simülasyonlar kapalı',
            self::GuestExam => 'Misafir denemesi kapalı',
            self::CodeExam => 'Kodla sınav kapalı',
            self::GoogleSignup => 'Google ile kayıt kapalı',
            self::MicrosoftSignup => 'Hotmail/Outlook ile kayıt kapalı',
        };
    }

    public function closedMessage(): string
    {
        return match ($this) {
            self::Registration => 'Şu anda yeni hesap oluşturulamıyor. Hesabınız varsa giriş yapabilirsiniz; lütfen daha sonra tekrar deneyin.',
            self::TeacherApplication => 'Şu anda yeni öğretmen başvurusu alınmıyor. Lütfen daha sonra tekrar deneyin.',
            self::InstitutionApplication => 'Şu anda yeni kurum başvurusu alınmıyor. Lütfen daha sonra tekrar deneyin.',
            self::PublicQna, self::News => 'Bu bölüm şu anda kullanılamıyor.',
            self::BotProtection => 'Robot doğrulaması şu anda kapalı.',
            self::HighSchool => 'Lise (9–12) ve TYT/AYT içerikleri yakında eklenecek.',
            self::InteractiveCatalog => 'Oyunlar ve simülasyonlar şu anda kapalı.',
            self::GuestExam => 'Misafir denemesi şu anda kapalı.',
            self::CodeExam => 'Kodla sınav girişi şu anda kapalı.',
            self::GoogleSignup => 'Google ile kayıt şu anda kapalı. E-postayla kaydolabilirsin.',
            self::MicrosoftSignup => 'Hotmail/Outlook ile kayıt şu anda kapalı. E-postayla kaydolabilirsin.',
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
            self::BotProtection, self::HighSchool => [],
            self::InteractiveCatalog => ['app_student_games', 'app_student_simulations', 'app_public_games', 'app_public_simulations', 'app_interactive_player', 'app_interactive_play', 'app_interactive_result'],
            self::GuestExam => ['app_guest_exam_index', 'app_guest_exam_start', 'app_guest_exam_solve', 'app_guest_exam_answer', 'app_guest_exam_finish', 'app_guest_exam_result'],
            self::GoogleSignup => ['app_register_google'],
            self::MicrosoftSignup => ['app_register_microsoft'],
            self::CodeExam => ['app_code_exam_enter', 'app_code_exam_solve', 'app_code_exam_answer', 'app_code_exam_finish', 'app_code_exam_result', 'app_teacher_exam_code_issue', 'app_teacher_exam_code_revoke'],
        };
    }

    public function defaultEnabled(): bool
    {
        return !\in_array($this, [self::BotProtection, self::HighSchool, self::InteractiveCatalog, self::GuestExam, self::CodeExam, self::GoogleSignup, self::MicrosoftSignup], true);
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
