<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * Genel hata şablonu durum koduna göre doğru başlığı gösterir: POST'a özel adrese GET (405)
 * önceden "500 Bir sorun oluştu" diye görünüyordu.
 */
final class ErrorPageStatusTextTest extends KernelTestCase
{
    public function testMethodNotAllowedIsNotShownAsServerError(): void
    {
        $html = $this->render(405);
        self::assertStringContainsString('<span>405</span>', $html);
        self::assertStringContainsString('Bu adres doğrudan açılamaz', $html);
        self::assertStringNotContainsString('<span>500</span>', $html);
    }

    public function testTooManyRequestsAndServerError(): void
    {
        self::assertStringContainsString('Çok fazla deneme', $this->render(429));
        $html = $this->render(500);
        self::assertStringContainsString('<span>500</span>', $html);
        self::assertStringContainsString('Bir sorun oluştu', $html);
        self::assertStringContainsString('İstek tamamlanamadı', $this->render(410));
    }

    private function render(int $code): string
    {
        self::bootKernel();
        $twig = static::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);

        return $twig->render('@Twig/Exception/error.html.twig', ['status_code' => $code, 'status_text' => '']);
    }
}
