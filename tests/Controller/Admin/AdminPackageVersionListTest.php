<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Tests\Support\CommerceScenario;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Paket ayrıntısında taslak sürümler listelenir (önceden varlık parametresi UUID tipine çevrilmediği için
 * sorgu boş dönüyor, "Sürüm hazırla" sonrası liste "0 sürüm" kalıyordu).
 */
final class AdminPackageVersionListTest extends WebTestCase
{
    public function testDraftVersionAppearsOnPackageDetail(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $scenario = new CommerceScenario(static::getContainer(), $em);
        $sa = $scenario->superAdmin('pkgver_'.bin2hex(random_bytes(3)).'@example.com');
        $client->loginUser($sa);

        $crawler = $client->request('GET', '/yonetim/paketler/yeni');
        $client->submit($crawler->selectButton('Taslağı kaydet')->form([
            'code' => 'pkgver_'.bin2hex(random_bytes(3)),
            'name' => 'Sürüm listesi paketi',
            'target_type' => 'individual',
            'default_validity_days' => '30',
        ]));
        $detailUrl = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/yonetim/paketler/', $detailUrl);

        $crawler = $client->request('GET', $detailUrl);
        self::assertSelectorTextContains('body', 'Bu paket için henüz sürüm hazırlanmamış.');
        $client->submit($crawler->selectButton('Sürüm hazırla')->form());
        $client->followRedirect();

        self::assertSelectorTextContains('body', '1 sürüm');
        self::assertSelectorTextContains('body', 'Sürüm 1');
        self::assertSelectorTextNotContains('body', 'Bu paket için henüz sürüm hazırlanmamış.');
        self::assertSelectorExists('form[action$="/kapsam"] select[name="grade_level"]');
        self::assertSelectorNotExists('form[action$="/yayinla"]');

        // Kapsam eklenince sürüm "1 öğe" sayılır ve "Sürümü yayına al" çıkar (önceden IDENTITY ikili kimlik
        // döndürdüğü için sayaç hep 0 kalıyor, düğme hiç görünmüyordu).
        $crawler = $client->request('GET', $detailUrl);
        $client->submit($crawler->filter('form[action$="/kapsam"]')->form(['grade_level' => '5']));
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Sürüme sınıf kapsamı eklendi.');
        self::assertSelectorTextContains('body', '1 öğe');
        self::assertSelectorExists('form[action$="/yayinla"]');
    }
}
