<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * Authoritative registry of homepage sections, their default order, and fixed constraints.
 *
 * Sections targeted by fixed internal anchor links (Hero `#icerikler`, `#kurumlar` = the Closing band itself,
 * features `#vitrin`/`#ogretmenler`, and homepage/public footers `#vitrin`/`#ogretmenler`/`#kurumlar`/`#her-ekran`)
 * remain mandatory visible so hiding a section can never leave dead CTA or footer links.
 * Hero stays fixed first and Closing stays fixed last.
 */
final class HomepageSectionCatalog
{
    public const KEY_HERO = 'hero';
    public const KEY_CLOSING = 'closing';

    /**
     * @var list<HomepageSectionDefinition>|null
     */
    private static ?array $definitions = null;

    /**
     * @return list<HomepageSectionDefinition>
     */
    public static function all(): array
    {
        if (null !== self::$definitions) {
            return self::$definitions;
        }

        self::$definitions = [
            new HomepageSectionDefinition(
                key: self::KEY_HERO,
                domId: null,
                title: 'Üst kapak (Hero)',
                description: 'Sayfanın ana başlığı (h1), ücretsiz başlama çağrısı, içerik keşfi bağlantısı ve ana görsel.',
                template: 'homepage/_hero.html.twig',
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Sabit üst konum ve zorunlu görünürlük: tek ana başlık (h1) ve #icerikler CTA bağlantısını korur.',
            ),
            new HomepageSectionDefinition(
                key: 'siniflar',
                domId: 'siniflar',
                title: 'Sınıfını seç, içerikleri keşfet',
                description: '1–8. sınıf sekmeleri ve yayımlanmış ders kataloğu kartları.',
                template: 'homepage/_grade_levels.html.twig',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
            ),
            new HomepageSectionDefinition(
                key: 'adimlar',
                domId: 'adimlar',
                title: '4 adımda başarıya ulaş',
                description: 'Öğren, çöz, analiz et ve gelişimini izle adımları.',
                template: 'homepage/_steps.html.twig',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
            ),
            new HomepageSectionDefinition(
                key: 'seviyeler',
                domId: 'seviyeler',
                title: 'Her seviyede yeni bir keşif',
                description: 'İlkokul, Ortaokul, Lise ve Üniversite Hazırlık kademe kartları.',
                template: 'homepage/_education_levels.html.twig',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
            ),
            new HomepageSectionDefinition(
                key: 'vitrin',
                domId: 'vitrin',
                title: 'Öğrenmenin pek çok yolu var (İçerik vitrini)',
                description: 'Dokümanlar, videolar, simülasyonlar, testler, Soru-Cevap (/soru-cevap) ve oyunlar vitrin kartları.',
                template: 'homepage/_learning_resources.html.twig',
                canReorder: true,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu görünür: Öğrenme adımları (#vitrin) ve alt bilgi “İçerik dünyası” bağlantıları bu bölüme işaret eder; Soru-Cevap (/soru-cevap) kartını barındırır.',
            ),
            new HomepageSectionDefinition(
                key: 'icerikler',
                domId: 'icerikler',
                title: 'İzlemekle kalma, öğrenmenin içine gir (Öğrenme adımları)',
                description: 'Keşfet, pekiştir ve gelişimini gör adımlarıyla ders kataloğu ve vitrin geçişleri.',
                template: 'homepage/_question_answer_promo.html.twig',
                canReorder: true,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu görünür: Hero bölümündeki “İçerikleri Keşfet” düğmesi doğrudan #icerikler hedefine bağlanır.',
            ),
            new HomepageSectionDefinition(
                key: 'ogretmenler',
                domId: 'ogretmenler',
                title: 'Birlikte daha güçlü (Öğretmenler ve veliler)',
                description: 'Öğretmen ve veli rolüne yönelik takip ve destek kartları.',
                template: 'homepage/_audiences.html.twig',
                canReorder: true,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu görünür: Öğrenme adımları ve alt bilgi (“Öğretmenler” / “Öğretmenler ve veliler”) bağlantıları doğrudan #ogretmenler hedefine işaret eder.',
            ),
            new HomepageSectionDefinition(
                key: 'kurumlar',
                domId: 'kurumlar',
                title: 'Kurumlar (kapanış bandına taşındı)',
                description: 'Ayrı kurum tanıtım bölümü kaldırıldı; #kurumlar bağlantıları kapanış bandındaki "Kurum başvurusu yap" düğmesine gider. Sıranın bir etkisi yoktur.',
                template: 'homepage/_institution_promo.html.twig',
                canReorder: true,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Bölüm artık bir şey göstermiyor; alt bilgideki “Kurumlar” / “Okullar için” bağlantıları kapanış bandına (#kurumlar) gider.',
            ),
            new HomepageSectionDefinition(
                key: 'neden',
                domId: 'neden',
                title: 'Neden Testlig?',
                description: 'Müfredat, sonuç analizi, ödev takibi ve veli raporu kartları.',
                template: 'homepage/_why.html.twig',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
            ),
            new HomepageSectionDefinition(
                key: 'her-ekran',
                domId: 'her-ekran',
                title: 'Evde, okulda, her ekranda',
                description: 'Masaüstü, tablet ve mobil uyumlu çalışma deneyimi tanıtımı.',
                template: 'homepage/_mobile_promo.html.twig',
                canReorder: true,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu görünür: Ana sayfa alt bilgisindeki “Her ekranda” bağlantısı doğrudan #her-ekran hedefine işaret eder.',
            ),
            new HomepageSectionDefinition(
                key: 'haberler',
                domId: 'haberler',
                title: 'Haberler ve öğrenme rehberleri',
                description: 'Yayındaki son 3 haber özeti, Tüm haberler (/haberler) ve Blog (/blog) bağlantıları.',
                template: 'homepage/_news.html.twig',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
            ),
            new HomepageSectionDefinition(
                key: self::KEY_CLOSING,
                domId: null,
                title: 'Alt kapanış çağrısı',
                description: 'Sayfa sonu ücretsiz kayıt ve kurumlar için eylem çağrısı.',
                template: 'homepage/_closing.html.twig',
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Sabit alt konum ve zorunlu görünürlük: her zaman son bölüm olarak görünür kalır.',
            ),
        ];

        return self::$definitions;
    }

    public static function find(string $key): ?HomepageSectionDefinition
    {
        foreach (self::all() as $definition) {
            if ($definition->key === $key) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        $keys = [];
        foreach (self::all() as $definition) {
            $keys[] = $definition->key;
        }

        return $keys;
    }

    /**
     * @return list<array{key: string, visible: bool}>
     */
    public static function defaultEntries(): array
    {
        $entries = [];
        foreach (self::all() as $definition) {
            $entries[] = [
                'key' => $definition->key,
                'visible' => $definition->defaultVisible,
            ];
        }

        return $entries;
    }

    /**
     * @return list<array{label: string, detail: string}>
     */
    public static function fixedChromeAreas(): array
    {
        return [
            [
                'label' => 'Üst menü ve hesap çubuğu',
                'detail' => 'Ana Sayfa (/), Sınıflar (/dersler), Haberler (/haberler) ile Giriş Yap / Kayıt Ol veya Hesabım / Çıkış eylemleri sabittir; bu ekrandan değiştirilmez.',
            ],
            [
                'label' => 'Alt bilgi (Footer) ve yasal bağlantılar',
                'detail' => 'Platform, Kurumlar, Destek ve Yasal bağlantılar (/gizlilik, /kullanim-kosullari, /cerez-politikasi, /cocuk-ve-veli-bilgilendirmesi) sabittir; gizlenemez veya silinemez.',
            ],
        ];
    }
}
