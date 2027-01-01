<?php

declare(strict_types=1);

namespace App\Tests\UiPreview;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class HomepagePreviewHeroContractTest extends WebTestCase
{
    public function testLiveHomeAndPreviewUseApprovedHeroWithoutLegacySummary(): void
    {
        $client = static::createClient();

        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $homeHtml = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('Her gün', $homeHtml);
        self::assertStringContainsString('/images/homepage/v3/hero-ekip.webp', $homeHtml);
        self::assertStringContainsString('hp-hero', $homeHtml);
        self::assertStringContainsString('Sınıfını seç, içerikleri keşfet.', $homeHtml);
        self::assertStringContainsString('Öğrenmenin pek çok yolu var.', $homeHtml);
        self::assertStringNotContainsString('Öğren, çöz, gelişimini gör.', $homeHtml);
        self::assertStringNotContainsString('Bugünkü öğrenme özeti', $homeHtml);
        self::assertStringNotContainsString('hero-preview', $homeHtml);
        self::assertStringNotContainsString('class="hero"', $homeHtml);

        $client->request('GET', '/onizleme/anasayfa-yeni');
        self::assertResponseIsSuccessful();
        $previewHtml = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('Her gün', $previewHtml);
        self::assertStringContainsString('biraz daha iyi.', $previewHtml);
        self::assertStringContainsString(
            'İlkokul ve ortaokul öğrencileri için MEB müfredatıyla uyumlu',
            $previewHtml,
        );
        self::assertStringContainsString('/images/homepage/v3/hero-ekip.webp', $previewHtml);
        self::assertStringContainsString('hp-hero', $previewHtml);
        self::assertStringNotContainsString('Bugünkü öğrenme özeti', $previewHtml);
        self::assertStringNotContainsString('class="hero"', $previewHtml);

        $previewCrawler = new Crawler($previewHtml);
        $hero = $previewCrawler->filter('section.hp-hero');
        self::assertCount(1, $hero);
        self::assertGreaterThan(0, $hero->filter('a:contains("Ücretsiz başla")')->count());
        self::assertGreaterThan(0, $hero->filter('a[href="#adimlar"]:contains("Nasıl çalışır?")')->count());
        self::assertSame(0, $hero->filter('form')->count());
        self::assertSame(0, $hero->filter('input[type="password"]')->count());
        self::assertSame(0, $hero->filter('[class*="carousel"], [class*="slider"]')->count());
    }

    public function testPreviewSectionsNavAndSafetyContracts(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/onizleme/anasayfa-yeni');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();

        self::assertSelectorTextContains('#siniflar', 'Sınıfını seç, içerikleri keşfet.');
        self::assertSelectorTextContains('#seviyeler', 'Her seviyede yeni bir keşif.');
        self::assertSelectorTextContains('#vitrin', 'Öğrenmenin pek çok yolu var.');
        self::assertSelectorTextContains('#icerikler', 'İzlemekle kalma, öğrenmenin içine gir.');
        self::assertSelectorTextContains('#ogretmenler', 'Herkes için özel Testlig');
        self::assertSelectorTextContains('#adimlar', '4 adımda başarıya ulaş');
        self::assertSelectorTextContains('#neden', 'Neden Testlig?');
        self::assertSelectorTextContains('#kurumlar', 'Öğrenme yolculuğuna bugün başla');
        self::assertSelectorTextContains('#her-ekran', 'Evde, okulda, her ekranda.');
        self::assertSelectorTextContains('#haberler', 'Haberler ve öğrenme rehberleri');
        self::assertSelectorExists('#dokumanlar');
        self::assertSelectorExists('#videolar');
        self::assertSelectorExists('#simulasyonlar');
        self::assertSelectorExists('#testler');
        self::assertSelectorExists('#soru-cevap');
        self::assertSelectorExists('#oyunlar');

        $navLabels = $crawler->filter('nav[aria-label="Ana menü"] a')->each(
            static fn (Crawler $node): string => trim($node->text()),
        );
        self::assertSame(['Ana Sayfa', 'Sınıflar', 'Haberler'], $navLabels);

        self::assertSame(0, $crawler->filter('a[href="#"]')->count());
        self::assertStringNotContainsString('href="#"', $html);
        self::assertDoesNotMatchRegularExpression('/type="email"|newsletter|mailchimp/i', $html);
        self::assertStringNotContainsStringIgnoringCase('google ads', $html);
        self::assertStringNotContainsStringIgnoringCase('googlesyndication', $html);
        self::assertStringNotContainsString('cdn.', mb_strtolower($html));
        self::assertStringNotContainsString('fonts.googleapis', mb_strtolower($html));
        self::assertDoesNotMatchRegularExpression('/data:image\\//i', $html);
        self::assertStringNotContainsString('OKUL PLATFORMU', mb_strtoupper($html));
        self::assertStringNotContainsString('mobile-app.png', $html);
        self::assertStringNotContainsStringIgnoringCase('mobil uygulamamız yayında', $html);
        self::assertStringNotContainsString('apps.apple.com', mb_strtolower($html));
        self::assertStringNotContainsString('play.google.com', mb_strtolower($html));
        self::assertStringNotContainsString('app-store-badge', $html);
        self::assertStringNotContainsString('google-play-badge', $html);

        self::assertSelectorTextContains('#seviyeler', 'İlkokul');
        self::assertSelectorTextContains('#seviyeler', 'Ortaokul');
        self::assertSelectorTextContains('#seviyeler', 'Lise');
        self::assertSelectorNotExists('#universite-hazirlik');
        self::assertCount(3, $crawler->filter('#seviyeler article.hp-vcard'));
        self::assertCount(6, $crawler->filter('#vitrin article.hp-vcard'));
        self::assertGreaterThanOrEqual(5, $crawler->filter('.hp-vcard__soon-badge')->count());
        self::assertSelectorTextContains('#haberler', 'Platform duyuruları ve eğitim rehberleri burada yer alacak.');
        self::assertCount(0, $crawler->filter('[data-testid="levels-soon"]'));
        self::assertCount(0, $crawler->filter('[data-testid="showcase-soon"]'));
        self::assertGreaterThanOrEqual(1, substr_count($html, 'Örnek arayüz — veriler temsilidir.'));
        self::assertStringContainsString('© '.date('Y').' Testlig', $html);
        self::assertSelectorExists('.hp-news-band');
        self::assertSelectorExists('.hp-section--devices');
        self::assertSelectorExists('a.skip-link');
        self::assertSelectorExists('[data-controller="grade-books"]');
        self::assertMatchesRegularExpression('#href="/assets/styles/tokens-[^"]+\\.css"#', $html);
        self::assertStringContainsString('--tl-font-display: "Space Grotesk"', (string) file_get_contents(\dirname(__DIR__, 2).'/assets/styles/app.css'));
        self::assertStringContainsString('--tl-cta: #3550e6', (string) file_get_contents(\dirname(__DIR__, 2).'/assets/styles/app.css'));
        self::assertLessThan(
            strpos($html, 'id="closing-title"') ?: \PHP_INT_MAX,
            strpos($html, 'id="haberler"') ?: \PHP_INT_MAX,
        );

        $sectionIds = $crawler->filter('section[id]')->each(
            static fn (Crawler $node): string => (string) $node->attr('id'),
        );
        self::assertSame($sectionIds, array_values(array_unique($sectionIds)));
        self::assertSame(
            ['siniflar', 'adimlar', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'neden', 'her-ekran', 'haberler', 'kurumlar'],
            $sectionIds,
        );
        foreach (['siniflar', 'adimlar', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'neden', 'her-ekran', 'haberler'] as $id) {
            self::assertSame(1, $crawler->filter('#'.$id)->count());
        }
    }

    public function testCanonicalPublicPreviewAssetsAndNoDuplicateTree(): void
    {
        $root = \dirname(__DIR__, 2);
        self::assertDirectoryExists($root.'/public/images/homepage-preview');
        self::assertDirectoryExists($root.'/public/images/homepage');
        self::assertDirectoryDoesNotExist($root.'/assets/images/homepage-preview');
        self::assertDirectoryDoesNotExist($root.'/assets/images');
        self::assertFileExists($root.'/src/Homepage/HomepageView.php');
        self::assertFileDoesNotExist($root.'/src/UiPreview/HomepagePreviewView.php');
        self::assertDirectoryExists($root.'/templates/homepage');
        self::assertDirectoryDoesNotExist($root.'/templates/ui_preview/homepage');

        foreach ([
            'hero-world.png',
            'hero-world-clean.png',
            'level-ilkokul.png',
            'level-ortaokul.png',
            'level-lise.png',
            'level-universite.png',
            'content-dokumanlar.png',
            'content-videolar.png',
            'content-simulasyonlar.png',
            'content-testler.png',
            'content-soru-cevap.png',
            'content-oyunlar.png',
            'path-discover.png',
            'path-practice.png',
            'path-progress.png',
            'audience-teacher.png',
            'audience-parent.png',
            'institution-panel.png',
            'devices-trio.png',
        ] as $file) {
            self::assertFileExists($root.'/public/images/homepage-preview/'.$file);
        }

        foreach ([
            'hero-world.png',
            'path-discover.png',
            'path-practice.png',
            'path-progress.png',
            'audience-teacher.png',
            'audience-parent.png',
            'institution-panel.png',
            'devices-trio.png',
            'category-0.png',
            'category-1.png',
            'category-2.png',
            'category-3.png',
            'category-4.png',
            'category-5.png',
            'category-6.png',
            'category-7.png',
            'category-8.png',
        ] as $file) {
            self::assertFileExists($root.'/public/images/homepage/'.$file);
        }

        self::assertFileDoesNotExist($root.'/public/images/homepage-preview/mobile-app.png');
        self::assertFileDoesNotExist($root.'/public/images/homepage-preview/logo.png');
        self::assertFileDoesNotExist($root.'/public/images/homepage-preview/favicon.png');
        self::assertFileDoesNotExist($root.'/public/images/homepage-preview/google-ads.png');

        $css = (string) file_get_contents($root.'/assets/styles/app.css');
        self::assertStringContainsString('.homepage-v2', $css);
        self::assertStringNotContainsString('.homepage-preview-v2', $css);
        self::assertStringNotContainsString('overflow-x: hidden', $css);
        self::assertStringNotContainsString('overflow-x:hidden', $css);
        self::assertDoesNotMatchRegularExpression('/^\\s*(body|header|footer|\\.btn|\\.card|\\.section|img)\\s*\\{/m', $this->homepageCssBlock($css));
    }

    private function homepageCssBlock(string $css): string
    {
        $pos = strpos($css, 'Homepage approved design');
        self::assertNotFalse($pos);

        return substr($css, $pos);
    }
}
