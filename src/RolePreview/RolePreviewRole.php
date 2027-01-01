<?php

declare(strict_types=1);

namespace App\RolePreview;

use App\Enum\UserRole;

/**
 * Roles a Super Admin can browse as ("Rol olarak gez"). Each maps to one demo account.
 */
enum RolePreviewRole: string
{
    case Student = 'ogrenci';
    case Parent = 'veli';
    case Teacher = 'ogretmen';
    case HeadTeacher = 'basogretmen';
    case ExpertTeacher = 'uzman';
    case Moderator = 'moderator';
    case Institution = 'kurum';

    public function label(): string
    {
        return match ($this) {
            self::Student => 'Öğrenci',
            self::Parent => 'Veli',
            self::Teacher => 'Öğretmen',
            self::HeadTeacher => 'Başöğretmen',
            self::ExpertTeacher => 'Uzman öğretmen',
            self::Moderator => 'Moderatör',
            self::Institution => 'Kurum',
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::Student => 'Sınıf seç ve öğrenci panelini gez',
            self::Parent => 'Demo öğrencinin velisi',
            self::Teacher => 'Öğretmen paneli',
            self::HeadTeacher => 'Çalışma alanı',
            self::ExpertTeacher => 'Çalışma alanı ve soru-cevap',
            self::Moderator => 'Onay kuyruğu',
            self::Institution => 'Testlig Demo Okulu yöneticisi (5-A sınıfı)',
        };
    }

    public function userRole(): UserRole
    {
        return match ($this) {
            self::Student => UserRole::Student,
            self::Parent => UserRole::Parent,
            self::Teacher => UserRole::Teacher,
            self::HeadTeacher => UserRole::HeadTeacher,
            self::ExpertTeacher => UserRole::ExpertTeacher,
            self::Moderator => UserRole::Moderator,
            self::Institution => UserRole::User,
        };
    }

    /** Undeliverable address (RFC 2606 .invalid): demo accounts never receive mail. */
    public function email(): string
    {
        return 'rol-onizleme-'.$this->value.'@demo.testlig.invalid';
    }

    public function firstName(): string
    {
        return 'Demo';
    }

    public function lastName(): string
    {
        return $this->label();
    }

    public static function forUser(\App\Entity\User $user): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->email() === $user->getNormalizedEmail()) {
                return $case;
            }
        }

        return null;
    }
}
