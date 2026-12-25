<?php

declare(strict_types=1);

namespace App\Gamification;

/**
 * X03: the fixed badge list. Each badge is earned when one counter reaches its goal.
 * Counters: tests (finished tests), correct (correct answers), topics (completed topics),
 * mistakes (wrong questions later solved correctly), streak (best run of active days).
 */
final class BadgeCatalog
{
    /**
     * @return list<array{key: string, title: string, description: string, counter: string, goal: int}>
     */
    public static function all(): array
    {
        return [
            ['key' => 'first_test', 'title' => 'İlk adım', 'description' => 'İlk testini bitir.', 'counter' => 'tests', 'goal' => 1],
            ['key' => 'tests_10', 'title' => 'Azimli', 'description' => '10 test bitir.', 'counter' => 'tests', 'goal' => 10],
            ['key' => 'tests_50', 'title' => 'Test ustası', 'description' => '50 test bitir.', 'counter' => 'tests', 'goal' => 50],
            ['key' => 'correct_100', 'title' => 'Yüz doğru', 'description' => 'Toplam 100 soruyu doğru cevapla.', 'counter' => 'correct', 'goal' => 100],
            ['key' => 'correct_500', 'title' => 'Doğru avcısı', 'description' => 'Toplam 500 soruyu doğru cevapla.', 'counter' => 'correct', 'goal' => 500],
            ['key' => 'topic_1', 'title' => 'Konu kâşifi', 'description' => 'İlk konunu bitir.', 'counter' => 'topics', 'goal' => 1],
            ['key' => 'topics_10', 'title' => 'Konu avcısı', 'description' => '10 konu bitir.', 'counter' => 'topics', 'goal' => 10],
            ['key' => 'mistakes_10', 'title' => 'Hatadan öğrenen', 'description' => 'Yanlışlarım\'dan 10 soruyu tekrar çözüp öğren.', 'counter' => 'mistakes', 'goal' => 10],
            ['key' => 'streak_3', 'title' => '3 günlük seri', 'description' => '3 gün üst üste çalış.', 'counter' => 'streak', 'goal' => 3],
            ['key' => 'streak_7', 'title' => 'Haftalık seri', 'description' => '7 gün üst üste çalış.', 'counter' => 'streak', 'goal' => 7],
            ['key' => 'streak_30', 'title' => 'Ay boyu', 'description' => '30 gün üst üste çalış.', 'counter' => 'streak', 'goal' => 30],
        ];
    }
}
