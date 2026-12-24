<?php

declare(strict_types=1);

namespace App\Enum;

enum QuestionReportReason: string
{
    case WrongAnswer = 'wrong_answer';
    case BrokenQuestion = 'broken_question';
    case Inappropriate = 'inappropriate';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::WrongAnswer => 'Doğru cevap yanlış görünüyor',
            self::BrokenQuestion => 'Soru hatalı veya eksik',
            self::Inappropriate => 'Uygunsuz içerik',
            self::Other => 'Diğer',
        };
    }
}
