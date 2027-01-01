<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\UserRole;
use App\Tests\Support\CommerceScenario;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Türkiye geneli rapor: Süper Yönetici açar, Excel ve yazdırma sayfası çalışır; diğer roller giremez.
 */
final class AdminNationalReportTest extends WebTestCase
{
    public function testSuperAdminOpensReportExcelAndPrint(): void
    {
        $client = static::createClient();
        $client->loginUser($this->scenario()->superAdmin('nrep_sa_'.bin2hex(random_bytes(3)).'@example.com'));

        $client->request('GET', '/yonetim/bolum/raporlar/turkiye');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Türkiye geneli başarı raporu');
        self::assertSelectorExists('select[name="il"]');
        self::assertSelectorExists('select[name="ilce"][disabled]');
        self::assertSelectorExists('[data-testid="nrep-xlsx"]');

        $client->request('GET', '/yonetim/bolum/raporlar/turkiye?il=bozuk&sinif=abc&baslangic=dun');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/yonetim/bolum/raporlar/turkiye.xlsx?sinif=5');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        self::assertStringStartsWith('PK', (string) $client->getInternalResponse()->getContent());

        $client->request('GET', '/yonetim/bolum/raporlar/turkiye/yazdir?sinif=5');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="nrep-print-table"]');
        self::assertSelectorTextContains('body', '5. sınıf');

        $client->request('GET', '/yonetim/bolum/raporlar');
        self::assertSelectorExists('a[href="/yonetim/bolum/raporlar/turkiye"]');
        self::assertSelectorExists('a[href="/yonetim/bolum/raporlar/bot-onizleme"]');

        $client->request('GET', '/yonetim/bolum/raporlar/bot-onizleme?sinif=5');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Kişisel test botu');
        self::assertSelectorTextContains('body', 'hiçbir öğrenciye test gönderilmez');
        self::assertSelectorExists('[data-testid="bot-with-data"]');
    }

    public function testOtherRolesCannotOpen(): void
    {
        $client = static::createClient();
        foreach ([UserRole::Teacher, UserRole::Moderator, UserRole::Student] as $role) {
            $client->loginUser($this->scenario()->activeUser('nrep_'.strtolower($role->name).'_'.bin2hex(random_bytes(3)).'@example.com', $role));
            foreach (['/yonetim/bolum/raporlar/turkiye', '/yonetim/bolum/raporlar/turkiye.xlsx', '/yonetim/bolum/raporlar/turkiye/yazdir', '/yonetim/bolum/raporlar/bot-onizleme'] as $url) {
                $client->request('GET', $url);
                self::assertSame(403, $client->getResponse()->getStatusCode(), $role->name.' '.$url);
            }
        }
    }

    private function scenario(): CommerceScenario
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return new CommerceScenario(static::getContainer(), $em);
    }
}
