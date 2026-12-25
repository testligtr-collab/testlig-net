<?php

declare(strict_types=1);

namespace App\Gamification;

/**
 * X03: activity day runs, by Istanbul calendar day.
 */
final class StreakCalculator
{
    public const TIMEZONE = 'Europe/Istanbul';

    /**
     * @param list<\DateTimeImmutable> $moments any instants; converted to Istanbul days
     *
     * @return array{current: int, best: int, active_today: bool}
     */
    public static function compute(array $moments, \DateTimeImmutable $now): array
    {
        $zone = new \DateTimeZone(self::TIMEZONE);
        $days = [];
        foreach ($moments as $moment) {
            $days[$moment->setTimezone($zone)->format('Y-m-d')] = true;
        }
        if ([] === $days) {
            return ['current' => 0, 'best' => 0, 'active_today' => false];
        }
        $sorted = array_keys($days);
        sort($sorted);

        $best = 0;
        $run = 0;
        $previous = null;
        foreach ($sorted as $day) {
            $run = (null !== $previous && $previous->modify('+1 day')->format('Y-m-d') === $day) ? $run + 1 : 1;
            $best = max($best, $run);
            $previous = new \DateTimeImmutable($day, $zone);
        }

        $today = $now->setTimezone($zone)->format('Y-m-d');
        $yesterday = $now->setTimezone($zone)->modify('-1 day')->format('Y-m-d');
        $activeToday = isset($days[$today]);
        $current = 0;
        if ($activeToday || isset($days[$yesterday])) {
            $cursor = new \DateTimeImmutable($activeToday ? $today : $yesterday, $zone);
            while (isset($days[$cursor->format('Y-m-d')])) {
                ++$current;
                $cursor = $cursor->modify('-1 day');
            }
        }

        return ['current' => $current, 'best' => $best, 'active_today' => $activeToday];
    }
}
