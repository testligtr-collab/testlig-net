<?php

declare(strict_types=1);

namespace App\Tests\GuestExam;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class GuestExamStartLimiterTest extends KernelTestCase
{
    public function testOneAddressCannotStartUnlimitedGuestRuns(): void
    {
        self::bootKernel();
        $factory = self::getContainer()->get('limiter.guest_exam_start');
        self::assertInstanceOf(RateLimiterFactory::class, $factory);

        $limiter = $factory->create('ip:test-'.bin2hex(random_bytes(4)));
        self::assertTrue($limiter->consume(200)->isAccepted());
        self::assertFalse($limiter->consume()->isAccepted());
    }
}
