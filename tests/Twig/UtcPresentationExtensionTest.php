<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Twig\UtcPresentationExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class UtcPresentationExtensionTest extends TestCase
{
    public function testLocaleDayFormatsTurkishWeekdayAndMonth(): void
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn(null);
        $extension = new UtcPresentationExtension($security);

        $label = $extension->formatLocaleDay(new \DateTimeImmutable('2026-12-18 12:00:00', new \DateTimeZone('Europe/Istanbul')));

        self::assertSame('Cuma, 18 Aralık', $label);
    }
}
