<?php

declare(strict_types=1);

namespace App\Tests\Tigi;

use App\Enum\TigiSection;
use App\Tigi\TigiMatchCandidate;
use App\Tigi\TigiMatcher;
use App\Tigi\TigiText;
use PHPUnit\Framework\TestCase;

final class TigiMatcherTest extends TestCase
{
    public function testReferenceQuestionsMatchTheCommittedKnowledgeBase(): void
    {
        $kb = $this->knowledgeBase();
        $matcher = new TigiMatcher();
        $failed = [];
        $total = 0;

        foreach ($this->cases() as $section => $cases) {
            $role = TigiSection::from($section);
            $candidates = $this->candidates($kb, $role);
            foreach ($cases as [$question, $expected]) {
                ++$total;
                $got = $matcher->match($question, $candidates, TigiSection::Genel === $role ? null : $role);
                if (null === $got || $got->sourceId !== $expected) {
                    $failed[] = $section.' | '.$question.' | beklenen '.$expected.' | çıkan '.($got instanceof TigiMatchCandidate ? $got->sourceId : 'yok');
                }
            }
        }

        self::assertSame(85, $total);
        self::assertSame([], $failed, implode("\n", $failed));
    }

    public function testOriginalSupportQuestionsAndSafetyIntents(): void
    {
        $kb = $this->knowledgeBase();
        $matcher = new TigiMatcher();
        $candidates = $this->candidates($kb, TigiSection::Genel);

        self::assertSame('ucret', $matcher->match('ücretli mi', $candidates)?->sourceId);
        self::assertSame('siniflar', $matcher->match('hangi sınıflar var', $candidates)?->sourceId);
        self::assertSame('sifre', $matcher->match('şifremi unuttum', $candidates)?->sourceId);
        self::assertNull($matcher->match('2x+3=11 çöz', $candidates));
        self::assertTrue(TigiText::isOffTopic('2x+3=11 çöz'));
        self::assertFalse(TigiText::isOffTopic('ödevimi nasıl gönderirim'));
        self::assertTrue(TigiText::containsPersonalData('şifrem: Gizli123'));
        self::assertNull($matcher->match('kuantum fiziği nedir acaba', $candidates));
    }

    /**
     * @return array<string, mixed>
     */
    private function knowledgeBase(): array
    {
        $path = \dirname(__DIR__, 2).'/data/tigi/bilgi-tabani-tam.json';
        $decoded = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $kb
     *
     * @return list<TigiMatchCandidate>
     */
    private function candidates(array $kb, TigiSection $section): array
    {
        $blocks = [];
        if (TigiSection::Genel !== $section) {
            $roleBlock = $kb['roller'][$section->value] ?? null;
            self::assertIsArray($roleBlock);
            $blocks[] = [$section, $roleBlock];
        }
        $general = $kb['genel'] ?? null;
        self::assertIsArray($general);
        $blocks[] = [TigiSection::Genel, $general];

        $candidates = [];
        foreach ($blocks as [$blockSection, $block]) {
            self::assertIsArray($block['yanitlar'] ?? null);
            foreach ($block['yanitlar'] as $row) {
                self::assertIsArray($row);
                $keywords = [];
                foreach ($row['anahtar'] as $keyword) {
                    self::assertIsString($keyword);
                    $keywords[] = $keyword;
                }
                $candidates[] = new TigiMatchCandidate(
                    (string) $row['id'],
                    $blockSection,
                    (string) $row['soru'],
                    $keywords,
                    (string) $row['yanit'],
                );
            }
        }

        return $candidates;
    }

    /**
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private function cases(): array
    {
        return [
            'genel' => [
                ['testlig ne işe yarar', 'nedir'],
                ['para ödüyor muyuz', 'ucret'],
                ['ücretsiz mi', 'ucret'],
                ['lise var mı', 'siniflar'],
                ['hangi dersler var', 'dersler'],
                ['meb müfredatına uygun mu', 'mufredat'],
                ['lgs hazırlık', 'lgs'],
                ['oyun var mı', 'oyun'],
                ['üye olmadan bakabilir miyim', 'misafir'],
                ['nasıl kayıt olurum', 'uyelik'],
                ['onay maili gelmedi', 'eposta-gelmedi'],
                ['şifremi unuttum', 'sifre'],
                ['giriş yapamıyorum', 'giris-sorun'],
                ['şifremi değiştirmek istiyorum', 'parola-degistir'],
                ['e-posta adresimi değiştirmek istiyorum', 'eposta-degistir'],
                ['hesabımı silmek istiyorum', 'hesap-sil'],
                ['google ile giriş', 'google'],
                ['telefon uygulaması var mı', 'mobil'],
                ['veli ne görür', 'veli'],
                ['çocuğumun bilgileri güvende mi', 'cocuk-guvenlik'],
                ['öğretmen başvurusu nasıl yapılır', 'ogretmen-basvuru'],
                ['okul olarak başvurmak istiyorum', 'kurum'],
                ['başvurum ne zaman onaylanır', 'basvuru-sure'],
                ['davet geldi ne yapacağım', 'davet'],
                ['size nasıl ulaşırım', 'iletisim'],
                ['hata buldum', 'hata'],
                ['kvkk', 'gizlilik'],
                ['kullanım koşulları', 'kosullar'],
                ['sen kimsin', 'tigi'],
                ['yazdıklarım kaydediliyor mu', 'tigi-kayit'],
                ['duyurular nerede', 'haberler'],
                ['geri bildirim ile destek farkı', 'destek-geri'],
            ],
            'ogrenci' => [
                ['ödevim nerede', 'o-odev'],
                ['ödevimi nasıl gönderirim', 'o-odev-teslim'],
                ['ödev teslim süresi geçti', 'o-odev-gec'],
                ['öğretmenin yorumu nerede', 'o-odev-not'],
                ['teste nasıl başlarım', 'o-test'],
                ['testlerimde test yok', 'o-test-yok'],
                ['test sonucum nerede', 'o-sonuc'],
                ['konu anlatımı nerede', 'o-ders'],
                ['oyunlar nerede', 'o-oyun'],
                ['öğretmene soru sormak istiyorum', 'o-qna'],
                ['velimi nasıl bağlarım', 'o-veli'],
                ['annemi eklemek istiyorum', 'o-veli'],
                ['sınıfım yanlış', 'o-sinif'],
                ['bildirimlerim nerede', 'o-bildirim'],
                ['panelde neler var', 'o-panel'],
            ],
            'veli' => [
                ['çocuğumu nasıl bağlarım', 'v-bagla'],
                ['kod çalışmıyor', 'v-kod'],
                ['test sonuçları nerede', 'v-sonuc'],
                ['ödevlerini görebilir miyim', 'v-odev'],
                ['iki çocuğum var', 'v-coklu'],
                ['bağlantıyı kaldırmak istiyorum', 'v-kaldir'],
            ],
            'ogretmen' => [
                ['ödev nasıl veririm', 't-odev'],
                ['teslimleri nasıl değerlendiririm', 't-odev-degerlendir'],
                ['testi sınıfa nasıl atarım', 't-ata'],
                ['sonuçları nerede görürüm', 't-sonuc'],
                ['soru nasıl eklerim', 't-soru'],
                ['excel ile soru yüklemek', 't-soru-toplu'],
                ['soruya resim ekleme', 't-soru-gorsel'],
                ['test nasıl oluştururum', 't-test'],
                ['içerik eklemek istiyorum', 't-icerik'],
                ['içeriğim neden yayınlanmadı', 't-inceleme'],
                ['öğrenci sorularını yanıtlama', 't-qna'],
                ['sınıflarım boş', 't-sinif-yok'],
            ],
            'kurum' => [
                ['nereden başlamalıyım', 'k-baslangic'],
                ['eğitim dönemi nasıl açılır', 'k-donem'],
                ['sınıf nasıl açarım', 'k-sinif'],
                ['öğretmen nasıl eklerim', 'k-ogretmen'],
                ['öğretmeni sınıfa atamak', 'k-ogretmen-ata'],
                ['öğrenci nasıl eklerim', 'k-ogrenci'],
                ['davetin süresi doldu', 'k-davet-yeniden'],
                ['öğrenciyi başka sınıfa aktarmak', 'k-aktar'],
                ['test nasıl atarım', 'k-test'],
                ['sonuçları nerede görürüm', 'k-sonuc'],
                ['sınıfı kapatmak', 'k-arsiv'],
            ],
            'admin' => [
                ['içerik nasıl yayımlarım', 'a-icerik'],
                ['müfredat nerede', 'a-mufredat'],
                ['meb programları', 'a-meb'],
                ['kurum başvurusu onaylama', 'a-kurum'],
                ['öğretmen başvurusu onay', 'a-ogretmen-basvuru'],
                ['moderatör yetkisi', 'a-yetki'],
                ['kim değiştirdi', 'a-denetim'],
                ['paketler nerede', 'a-ticaret'],
                ['tigi düzenleme', 'a-tigi'],
            ],
        ];
    }
}
