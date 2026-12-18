<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Stable, process-safe client addresses for HTTP tests that touch rate limiters.
 *
 * Uses the 198.18.0.0/15 documentation range so parallel PHPUnit processes and
 * methods do not share the same REMOTE_ADDR bucket by accident.
 */
final class UniqueClientIp
{
    private static int $counter = 0;

    public static function next(): string
    {
        ++self::$counter;
        $pid = \getmypid() ?: 1;
        // 198.18.0.0/15 → 131072 host addresses.
        $host = (($pid * 4099) + self::$counter) % 0x20000;
        $second = 18 + intdiv($host, 0x10000);
        $third = intdiv($host % 0x10000, 0x100);
        $fourth = $host % 0x100;

        return \sprintf('198.%d.%d.%d', $second, $third, $fourth);
    }
}
