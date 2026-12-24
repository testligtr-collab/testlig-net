<?php

declare(strict_types=1);

namespace App\Enum;

enum InstitutionType: string
{
    case School = 'school';
    case CourseCenter = 'course_center';
    case TutoringCenter = 'tutoring_center';
    case Other = 'other';
    /**
     * One teacher's own classes (Görev 83, 24.12.2026). The teacher is the only owner;
     * questions and tests published here are for that teacher's own classes only.
     */
    case Personal = 'personal_teacher';

    /**
     * Types a school or course can choose in applications and in the admin create form.
     *
     * @return list<self>
     */
    public static function organizational(): array
    {
        return [self::School, self::CourseCenter, self::TutoringCenter, self::Other];
    }

    public function label(): string
    {
        return match ($this) {
            self::School => 'Okul',
            self::CourseCenter => 'Kurs',
            self::TutoringCenter => 'Etüt merkezi',
            self::Other => 'Diğer',
            self::Personal => 'Öğretmenin kişisel sınıfları',
        };
    }
}
