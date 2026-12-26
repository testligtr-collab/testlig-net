<?php

declare(strict_types=1);

namespace App\Tests\Service\SiteCms;

use App\Enum\SiteCmsKind;
use App\Exception\SiteCmsException;
use App\Service\SiteCms\SiteCmsText;
use PHPUnit\Framework\TestCase;

final class SiteCmsTextTest extends TestCase
{
    public function testSafeLinksAndPlainTextAreAccepted(): void
    {
        self::assertSame('Soru başlığı', SiteCmsText::title('  Soru başlığı  '));
        self::assertSame('/dersler', SiteCmsText::href(SiteCmsKind::Footer, '/dersler'));
        self::assertSame('https://ornek.test/yardim', SiteCmsText::href(SiteCmsKind::Featured, 'https://ornek.test/yardim'));
        self::assertNull(SiteCmsText::href(SiteCmsKind::Faq, ''));
    }

    public function testHtmlAndUnsafeLinksAreRejected(): void
    {
        foreach (['<b>Soru</b>', "a\x01bc"] as $bad) {
            try {
                SiteCmsText::title($bad);
                self::fail('Unsafe title must be rejected.');
            } catch (SiteCmsException) {
            }
        }
        foreach (['javascript:alert(1)', '//evil.test', 'http://ornek.test', 'ornek.test', '/ders ler'] as $bad) {
            try {
                SiteCmsText::href(SiteCmsKind::Footer, $bad);
                self::fail('Unsafe link must be rejected: '.$bad);
            } catch (SiteCmsException) {
            }
        }
        $this->expectException(SiteCmsException::class);
        SiteCmsText::href(SiteCmsKind::Faq, '/sss');
    }
}
