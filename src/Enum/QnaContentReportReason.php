<?php

declare(strict_types=1);

namespace App\Enum;

enum QnaContentReportReason: string
{
    case Inappropriate = 'inappropriate';
    case PersonalData = 'personal_data';
    case Spam = 'spam';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Inappropriate => 'Uygunsuz içerik',
            self::PersonalData => 'Kişisel bilgi içeriyor',
            self::Spam => 'Spam veya alakasız',
            self::Other => 'Diğer',
        };
    }
}
