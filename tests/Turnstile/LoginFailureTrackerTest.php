<?php

declare(strict_types=1);

namespace App\Tests\Turnstile;

use App\Turnstile\LoginFailureTracker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class LoginFailureTrackerTest extends TestCase
{
    public function testChallengeStartsAfterThreeFailuresOnUsernameOrIp(): void
    {
        $tracker = new LoginFailureTracker(new ArrayAdapter());

        self::assertFalse($tracker->requiresChallenge('ogrenci@example.com', '203.0.113.8'));
        $tracker->record('ogrenci@example.com', '203.0.113.8');
        $tracker->record('ogrenci@example.com', '203.0.113.8');
        self::assertFalse($tracker->requiresChallenge('ogrenci@example.com', '203.0.113.8'));
        $tracker->record('baska@example.com', '203.0.113.8');
        self::assertTrue($tracker->requiresChallenge('yeni@example.com', '203.0.113.8'));
        self::assertFalse($tracker->requiresChallenge('ogrenci@example.com', '198.51.100.4'));
        $tracker->record('ogrenci@example.com', '198.51.100.4');
        self::assertTrue($tracker->requiresChallenge('ogrenci@example.com', '198.51.100.4'));
    }
}
