<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Public /kayit UX paths. Server maps these to roles; clients cannot pick privileges.
 *
 * Teacher/institution paths create a base ROLE_USER account only; pending applications
 * are submitted later after e-posta doğrulama (managers enforce active+verified).
 */
enum RegistrationFlow: string
{
    case Student = 'ogrenci';
    case Parent = 'veli';
    case TeacherApplication = 'ogretmen';
    case InstitutionApplication = 'kurum';

    public function initialGlobalRole(): UserRole
    {
        return match ($this) {
            self::Student => UserRole::Student,
            self::Parent => UserRole::Parent,
            self::TeacherApplication, self::InstitutionApplication => UserRole::User,
        };
    }

    public function accountType(): ?AccountType
    {
        return match ($this) {
            self::Student => AccountType::Student,
            self::Parent => AccountType::Parent,
            self::TeacherApplication, self::InstitutionApplication => null,
        };
    }

    public function requiresApplicationFollowUp(): bool
    {
        return match ($this) {
            self::TeacherApplication, self::InstitutionApplication => true,
            self::Student, self::Parent => false,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::Student => 'Öğrenci',
            self::Parent => 'Veli',
            self::TeacherApplication => 'Öğretmen başvurusu',
            self::InstitutionApplication => 'Kurum başvurusu',
        };
    }

    public function summary(): string
    {
        return match ($this) {
            self::Student => 'Dersler, testler ve gelişim takibi için öğrenci hesabı.',
            self::Parent => 'Çocuğunuzun öğrenme özetini takip etmek için veli hesabı.',
            self::TeacherApplication => 'Öğretmen erişimi için hesap oluşturup inceleme başvurusu gönderin.',
            self::InstitutionApplication => 'Kurum yetkilisi olarak hesap oluşturup inceleme başvurusu gönderin.',
        };
    }

    public function gatewayRoleKey(): string
    {
        return match ($this) {
            self::Student => 'student',
            self::Parent => 'parent',
            self::TeacherApplication => 'teacher',
            self::InstitutionApplication => 'institution',
        };
    }

    public function continueLabel(): string
    {
        return match ($this) {
            self::Student => 'Öğrenci olarak devam et',
            self::Parent => 'Veli olarak devam et',
            self::TeacherApplication => 'Öğretmen başvurusu ile devam et',
            self::InstitutionApplication => 'Kurum başvurusu ile devam et',
        };
    }

    public function characterAlt(): string
    {
        return match ($this) {
            self::Student => 'Öğrenci karakteri',
            self::Parent => 'Veli karakteri',
            self::TeacherApplication => 'Öğretmen karakteri',
            self::InstitutionApplication => 'Kurum karakteri',
        };
    }

    /**
     * @return list<string>
     */
    public function gatewayBullets(): array
    {
        return match ($this) {
            self::Student => [
                'Yayımlanmış sınıf ve ders kataloğundaki konulara göz atabilirsin.',
                'Sana atanan test ve ödevleri öğrenci panelinden tamamlarsın.',
                'Kayıt sonrası e-posta doğrulaması gerekir; ardından öğrenci alanına giriş yaparsın.',
            ],
            self::Parent => [
                'Veli panelinde bağlı çocukların özet bilgilerini görürsün.',
                'Çocuk bağlantısı bu kayıt adımında kurulmaz; yalnız veli hesabı oluşur.',
                'E-posta doğrulamasından sonra veli alanına giriş yapabilirsin.',
            ],
            self::TeacherApplication => [
                'Önce e-posta ile temel hesap oluşturursun; öğretmen rolü otomatik verilmez.',
                'Doğrulama ve girişten sonra öğretmen başvuru formunu doldurursun.',
                'Başvurun incelenene kadar öğretmen çalışma alanı açılmaz.',
            ],
            self::InstitutionApplication => [
                'Kurum yetkilisi olarak temel hesap oluşturursun; kurum kaydı bu adımda açılmaz.',
                'E-posta doğrulamasından sonra kurum başvurusunu gönderirsin.',
                'Başvurun onaylanana kadar kurum yönetim paneli açılmaz.',
            ],
        };
    }

    /**
     * @return list<self>
     */
    public static function publicChoices(): array
    {
        return [
            self::Student,
            self::Parent,
            self::TeacherApplication,
            self::InstitutionApplication,
        ];
    }
}
