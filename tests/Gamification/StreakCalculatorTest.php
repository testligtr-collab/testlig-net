<?php

declare(strict_types=1);

namespace App\Tests\Gamification;

use App\Gamification\StreakCalculator;
use App\Gamification\StudentAchievements;
use PHPUnit\Framework\TestCase;

final class StreakCalculatorTest extends TestCase
{
    public function testEmptyActivityHasNoStreak(): void
    {
        self::assertSame(['current' => 0, 'best' => 0, 'active_today' => false], StreakCalculator::compute([], new \DateTimeImmutable('2026-12-25 12:00:00 UTC')));
    }

    public function testRunsUseIstanbulDaysAndYesterdayKeepsTheStreak(): void
    {
        $now = new \DateTimeImmutable('2026-12-25 09:00:00 UTC');
        $moments = [
            // 21:30 UTC on the 22nd is already the 23rd in Istanbul.
            new \DateTimeImmutable('2026-12-22 21:30:00 UTC'),
            new \DateTimeImmutable('2026-12-24 08:00:00 UTC'),
            new \DateTimeImmutable('2026-12-24 10:00:00 UTC'),
            // An older run of four days.
            new \DateTimeImmutable('2026-12-01 10:00:00 UTC'),
            new \DateTimeImmutable('2026-12-02 10:00:00 UTC'),
            new \DateTimeImmutable('2026-12-03 10:00:00 UTC'),
            new \DateTimeImmutable('2026-12-04 10:00:00 UTC'),
        ];
        self::assertSame(['current' => 2, 'best' => 4, 'active_today' => false], StreakCalculator::compute($moments, $now));

        $moments[] = new \DateTimeImmutable('2026-12-25 08:00:00 UTC');
        self::assertSame(['current' => 3, 'best' => 4, 'active_today' => true], StreakCalculator::compute($moments, $now));
    }

    public function testAGapBreaksTheCurrentStreak(): void
    {
        $now = new \DateTimeImmutable('2026-12-25 09:00:00 UTC');
        $result = StreakCalculator::compute([new \DateTimeImmutable('2026-12-22 10:00:00 UTC'), new \DateTimeImmutable('2026-12-23 10:00:00 UTC')], $now);
        self::assertSame(0, $result['current']);
        self::assertSame(2, $result['best']);
    }

    public function testLevelThresholds(): void
    {
        self::assertSame(1, StudentAchievements::levelFor(0));
        self::assertSame(1, StudentAchievements::levelFor(49));
        self::assertSame(2, StudentAchievements::levelFor(50));
        self::assertSame(3, StudentAchievements::levelFor(150));
        self::assertSame(4, StudentAchievements::levelFor(300));
        self::assertSame(500, StudentAchievements::pointsForLevel(5));
    }
}
