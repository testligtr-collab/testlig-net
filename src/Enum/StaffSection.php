<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Kısıtlı yöneticilerin (moderatör, baş öğretmen, uzman öğretmen) çalıştığı bölümler.
 * Süper Yönetici “Rol bölümleri” sayfasından rol başına açıp kapatır; kayıt yoksa açıktır.
 */
enum StaffSection: string
{
    case Lessons = 'lessons';
    case Questions = 'questions';
    case Tests = 'tests';
    case Videos = 'videos';
    case Documents = 'documents';
    case Simulations = 'simulations';
    case Games = 'games';
    case Support = 'support';
    case Qna = 'qna';
    case Reports = 'reports';
    case Weaknesses = 'weaknesses';
    case TeacherTracking = 'teacher_tracking';
    case Tigi = 'tigi';

    public function label(): string
    {
        return match ($this) {
            self::Lessons => 'Dersler ve öğrenme içerikleri',
            self::Questions => 'Soru havuzu',
            self::Tests => 'Testler',
            self::Videos => 'Videolar',
            self::Documents => 'Dokümanlar',
            self::Simulations => 'Simülasyonlar',
            self::Games => 'Oyunlar',
            self::Support => 'Destek talepleri',
            self::Qna => 'Soru-Cevap',
            self::Reports => 'Raporlar',
            self::Weaknesses => 'Üyelerin eksik ve zayıf yönleri',
            self::TeacherTracking => 'Öğretmen takibi',
            self::Tigi => 'Tigi',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Lessons => 'Konu anlatımı yaz, düzenle, incele, yayımla',
            self::Questions => 'Soru yaz, düzenle, incele, yayımla',
            self::Tests => 'Test oluştur, yayımla, kataloğa yerleştir',
            self::Videos => 'Video ekle, kataloğa bağla, kaldır',
            self::Documents => 'PDF ekle, onayla, kaldır',
            self::Simulations => 'Simülasyon ekle, yayımla, kaldır',
            self::Games => 'Oyun ekle, yayımla, kaldır',
            self::Support => 'Üye taleplerini gör ve yanıtla',
            self::Qna => 'Öğrenci sorularını yanıtla',
            self::Reports => 'Türkiye geneli, il-ilçe, ünite ve kazanım başarısı',
            self::Weaknesses => 'Zorlanılan kazanımlar ve takviye içerik',
            self::TeacherTracking => 'Öğretmenlerin içerik ve sınıf etkinliği',
            self::Tigi => 'Tigi yanıtları ve hazır sorular',
        };
    }

    /** Bu bölümün sitede henüz kısıtlı yöneticiye açılmış bir ekranı var mı (yoksa ayar şimdiden saklanır). */
    public function hasStaffScreen(): bool
    {
        return \in_array($this, [self::Lessons, self::Questions, self::Tests, self::Support, self::Qna, self::Reports, self::Tigi], true);
    }

    /** @return list<UserRole> */
    public static function staffRoles(): array
    {
        return [UserRole::ExpertTeacher, UserRole::HeadTeacher, UserRole::Moderator];
    }

    public static function staffRoleLabel(UserRole $role): string
    {
        return match ($role) {
            UserRole::ExpertTeacher => 'Uzman öğretmen',
            UserRole::HeadTeacher => 'Baş öğretmen',
            UserRole::Moderator => 'Moderatör',
            default => $role->value,
        };
    }
}
