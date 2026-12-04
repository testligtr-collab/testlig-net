<?php

declare(strict_types=1);

namespace App\Navigation;

use Symfony\Component\Uid\Uuid;

/**
 * Authoritative catalog of visitor top navigation and footer groups/items.
 *
 * No free URLs, HTML, Twig paths, external links, or custom items can be entered or saved;
 * routes and anchors always resolve from these server-registered definitions.
 */
final class MenuFooterCatalog
{
    public const GROUP_HEADER = 'header';
    public const GROUP_FOOTER_EXPLORE = 'footer_explore';
    public const GROUP_FOOTER_GUIDANCE = 'footer_guidance';
    public const GROUP_FOOTER_ACCOUNT = 'footer_account';
    public const GROUP_FOOTER_LEGAL = 'footer_legal';

    /**
     * Stored layout entries for managed CMS pages use this key prefix followed by the page UUID
     * (for example "page:018f..."). Labels and visitor URLs always resolve server-side from the
     * SitePage record; no free URL, label, or HTML can be stored through the layout form.
     */
    public const PAGE_KEY_PREFIX = 'page:';

    /**
     * Optional homepage Yakında "Hakkımızda" target stored beside group lists in layout_config.
     * Value is a bare SitePage UUID string (not a page: key). Empty/absent means the
     * Hazırlanıyor placeholder. No Doctrine migration is required for this JSON field.
     */
    public const ABOUT_PAGE_ID_KEY = 'about_page_id';

    public const SHELL_HOMEPAGE = 'homepage';
    public const SHELL_PUBLIC = 'public';
    public const SHELL_CATALOG = 'catalog';

    /**
     * @var list<MenuFooterGroupDefinition>|null
     */
    private static ?array $groups = null;

    /**
     * @var list<MenuFooterItemDefinition>|null
     */
    private static ?array $items = null;

    /**
     * @return list<MenuFooterGroupDefinition>
     */
    public static function groups(): array
    {
        if (null !== self::$groups) {
            return self::$groups;
        }

        self::$groups = [
            new MenuFooterGroupDefinition(
                key: self::GROUP_HEADER,
                title: 'Üst menü (Masaüstü ve Mobil Çekmece)',
                description: 'Ana sayfa, ders kataloğu, haberler, blog, soru-cevap, giriş/kayıt ve hukuk kabuklarında masaüstü üst çubuğu ile mobil çekmece aynı sırayı kullanır.',
                hasEditableItems: true,
            ),
            new MenuFooterGroupDefinition(
                key: self::GROUP_FOOTER_EXPLORE,
                title: 'Alt bilgi: Keşfet ve Platform',
                description: 'Ana sayfada “Keşfet”, genel sayfalarda “Platform”, katalog ve blog kabuklarında “Keşfet” sütunundaki keşif bağlantılarını düzenler.',
                hasEditableItems: true,
            ),
            new MenuFooterGroupDefinition(
                key: self::GROUP_FOOTER_GUIDANCE,
                title: 'Alt bilgi: Rehberlik ve Kurumlar',
                description: 'Ana sayfa “Rehberlik” ve genel sayfa “Kurumlar” sütunlarındaki bölüm çapa bağlantılarını yönetir. Hedef bölüm #250 kapsamında gizlenirse ölü çapa otomatik bastırılır.',
                hasEditableItems: true,
            ),
            new MenuFooterGroupDefinition(
                key: self::GROUP_FOOTER_ACCOUNT,
                title: 'Alt bilgi: Hesap ve Giriş Bağlantıları (Kilitli)',
                description: 'Üyelik başlangıcı ve giriş erişimi her kabukta kilitli olarak korunur; gizlenemez veya gruptan çıkarılamaz.',
                hasEditableItems: false,
            ),
            new MenuFooterGroupDefinition(
                key: self::GROUP_FOOTER_LEGAL,
                title: 'Alt bilgi: Yasal Bağlantılar (Kilitli)',
                description: 'Gizlilik, kullanım koşulları, çerez ve çocuk/veli bilgilendirme bağlantıları tüm alt bilgi kabuklarında zorunlu ve kilitlidir.',
                hasEditableItems: false,
            ),
        ];

        return self::$groups;
    }

    /**
     * @return list<MenuFooterItemDefinition>
     */
    public static function items(): array
    {
        if (null !== self::$items) {
            return self::$items;
        }

        self::$items = [
            // Header group
            new MenuFooterItemDefinition(
                key: 'header_home',
                groupKey: self::GROUP_HEADER,
                label: 'Ana Sayfa',
                route: 'app_home',
                fragment: null,
                targetDisplay: '/',
                activePrefix: null,
                publicNavId: 'home',
                targetHomepageSectionKey: null,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Sabit ilk konum ve zorunlu görünürlük: ana sayfaya dönüş bağlantısını tüm üst ve mobil menülerde korur.',
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),
            new MenuFooterItemDefinition(
                key: 'header_catalog',
                groupKey: self::GROUP_HEADER,
                label: 'Sınıflar',
                route: 'app_public_catalog',
                fragment: null,
                targetDisplay: '/dersler',
                activePrefix: 'app_public_catalog',
                publicNavId: 'catalog',
                targetHomepageSectionKey: null,
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),
            new MenuFooterItemDefinition(
                key: 'header_news',
                groupKey: self::GROUP_HEADER,
                label: 'Haberler',
                route: 'app_news_index',
                fragment: null,
                targetDisplay: '/haberler',
                activePrefix: 'app_news_',
                publicNavId: 'news',
                targetHomepageSectionKey: null,
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),

            // Footer: Explore / Platform group
            new MenuFooterItemDefinition(
                key: 'footer_home',
                groupKey: self::GROUP_FOOTER_EXPLORE,
                label: 'Ana Sayfa',
                route: 'app_home',
                fragment: null,
                targetDisplay: '/',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Sabit konum ve zorunlu görünürlük: alt bilgi içinde ana sayfaya dönüş bağlantısını korur (ana sayfada Testlig sütununda yer alır).',
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_catalog',
                groupKey: self::GROUP_FOOTER_EXPLORE,
                label: 'Sınıflar',
                route: 'app_public_catalog',
                fragment: null,
                targetDisplay: '/dersler',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
                shellLabels: [
                    self::SHELL_CATALOG => 'Dersleri keşfet',
                ],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_showcase',
                groupKey: self::GROUP_FOOTER_EXPLORE,
                label: 'İçerik dünyası',
                route: 'app_home',
                fragment: 'vitrin',
                targetDisplay: '/#vitrin',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: 'vitrin',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_news',
                groupKey: self::GROUP_FOOTER_EXPLORE,
                label: 'Haberler',
                route: 'app_news_index',
                fragment: null,
                targetDisplay: '/haberler',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_blog',
                groupKey: self::GROUP_FOOTER_EXPLORE,
                label: 'Blog',
                route: 'app_blog_index',
                fragment: null,
                targetDisplay: '/blog',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),

            // Footer: Guidance / Institutions group
            new MenuFooterItemDefinition(
                key: 'footer_teachers',
                groupKey: self::GROUP_FOOTER_GUIDANCE,
                label: 'Öğretmenler',
                route: 'app_home',
                fragment: 'ogretmenler',
                targetDisplay: '/#ogretmenler',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: 'ogretmenler',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC],
                shellLabels: [
                    self::SHELL_PUBLIC => 'Öğretmenler ve veliler',
                ],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_institutions',
                groupKey: self::GROUP_FOOTER_GUIDANCE,
                label: 'Kurumlar',
                route: 'app_home',
                fragment: 'kurumlar',
                targetDisplay: '/#kurumlar',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: 'kurumlar',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC],
                shellLabels: [
                    self::SHELL_PUBLIC => 'Okullar için',
                ],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_everywhere',
                groupKey: self::GROUP_FOOTER_GUIDANCE,
                label: 'Her ekranda',
                route: 'app_home',
                fragment: 'her-ekran',
                targetDisplay: '/#her-ekran',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: 'her-ekran',
                canReorder: true,
                canHide: true,
                defaultVisible: true,
                lockNote: null,
                shells: [self::SHELL_HOMEPAGE],
            ),

            // Footer: Account links (locked mandatory)
            new MenuFooterItemDefinition(
                key: 'footer_register',
                groupKey: self::GROUP_FOOTER_ACCOUNT,
                label: 'Kayıt Ol',
                route: 'app_register',
                fragment: null,
                targetDisplay: '/kayit',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu ve kilitli: ziyaretçi kayıt bağlantısı alt bilgiden kaldırılamaz.',
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
                shellLabels: [
                    self::SHELL_HOMEPAGE => 'Ücretsiz Başla',
                    self::SHELL_CATALOG => 'Ücretsiz hesap oluştur',
                ],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_login',
                groupKey: self::GROUP_FOOTER_ACCOUNT,
                label: 'Giriş Yap',
                route: 'app_login',
                fragment: null,
                targetDisplay: '/giris',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu ve kilitli: ziyaretçi giriş bağlantısı alt bilgiden kaldırılamaz.',
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
                shellLabels: [
                    self::SHELL_CATALOG => 'Giriş yap',
                ],
            ),

            // Footer: Legal links (locked mandatory, synced with legal/_links.html.twig)
            new MenuFooterItemDefinition(
                key: 'footer_legal_privacy',
                groupKey: self::GROUP_FOOTER_LEGAL,
                label: 'Gizlilik',
                route: 'app_legal_privacy',
                fragment: null,
                targetDisplay: '/gizlilik',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu ve kilitli yasal bağlantı.',
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_legal_terms',
                groupKey: self::GROUP_FOOTER_LEGAL,
                label: 'Kullanım Koşulları',
                route: 'app_legal_terms',
                fragment: null,
                targetDisplay: '/kullanim-kosullari',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu ve kilitli yasal bağlantı.',
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_legal_cookies',
                groupKey: self::GROUP_FOOTER_LEGAL,
                label: 'Çerez Politikası',
                route: 'app_legal_cookies',
                fragment: null,
                targetDisplay: '/cerez-politikasi',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu ve kilitli yasal bağlantı.',
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),
            new MenuFooterItemDefinition(
                key: 'footer_legal_children',
                groupKey: self::GROUP_FOOTER_LEGAL,
                label: 'Çocuk ve Veli Bilgilendirmesi',
                route: 'app_legal_children',
                fragment: null,
                targetDisplay: '/cocuk-ve-veli-bilgilendirmesi',
                activePrefix: null,
                publicNavId: null,
                targetHomepageSectionKey: null,
                canReorder: false,
                canHide: false,
                defaultVisible: true,
                lockNote: 'Zorunlu ve kilitli yasal bağlantı.',
                shells: [self::SHELL_HOMEPAGE, self::SHELL_PUBLIC, self::SHELL_CATALOG],
            ),
        ];

        return self::$items;
    }

    public static function pageKey(Uuid $pageId): string
    {
        return self::PAGE_KEY_PREFIX.$pageId->toRfc4122();
    }

    /**
     * Returns the page UUID carried by a stored page entry key, or null for catalog keys and
     * malformed values.
     */
    public static function pageIdFromKey(string $key): ?Uuid
    {
        if (!str_starts_with($key, self::PAGE_KEY_PREFIX)) {
            return null;
        }

        $raw = substr($key, \strlen(self::PAGE_KEY_PREFIX));
        if ('' === $raw || !Uuid::isValid($raw)) {
            return null;
        }

        return Uuid::fromString($raw);
    }

    /**
     * Managed CMS pages can be placed only in groups whose items the SuperAdmin may edit;
     * locked account and legal groups never accept page entries.
     */
    public static function supportsPageItems(string $groupKey): bool
    {
        return \in_array($groupKey, [
            self::GROUP_HEADER,
            self::GROUP_FOOTER_EXPLORE,
            self::GROUP_FOOTER_GUIDANCE,
        ], true);
    }

    public static function findGroup(string $groupKey): ?MenuFooterGroupDefinition
    {
        foreach (self::groups() as $group) {
            if ($group->key === $groupKey) {
                return $group;
            }
        }

        return null;
    }

    public static function findItem(string $itemKey): ?MenuFooterItemDefinition
    {
        foreach (self::items() as $item) {
            if ($item->key === $itemKey) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return list<MenuFooterItemDefinition>
     */
    public static function itemsForGroup(string $groupKey): array
    {
        $filtered = [];
        foreach (self::items() as $item) {
            if ($item->groupKey === $groupKey) {
                $filtered[] = $item;
            }
        }

        return $filtered;
    }

    /**
     * @return array<string, list<array{key: string, visible: bool}>>
     */
    public static function defaultEntries(): array
    {
        $entries = [];
        foreach (self::groups() as $group) {
            $groupEntries = [];
            foreach (self::itemsForGroup($group->key) as $item) {
                $groupEntries[] = [
                    'key' => $item->key,
                    'visible' => $item->defaultVisible,
                ];
            }
            $entries[$group->key] = $groupEntries;
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    public static function defaultKeysForGroup(string $groupKey): array
    {
        $keys = [];
        foreach (self::itemsForGroup($groupKey) as $item) {
            $keys[] = $item->key;
        }

        return $keys;
    }

    /**
     * @return list<array{label: string, detail: string}>
     */
    public static function fixedChromeAreas(): array
    {
        return [
            [
                'label' => 'Marka logosu ve ana sayfaya dönüş',
                'detail' => 'Tüm ziyaretçi üst çubuklarındaki Testlig logosu (/) ve menü/alt bilgi Ana Sayfa bağlantıları her zaman görünür ve kilitlidir.',
            ],
            [
                'label' => 'Üst çubuk ve çekmece hesap eylemleri',
                'detail' => 'Anonim ziyaretçiler için Giriş Yap (/giris) ve Kayıt Ol (/kayit), oturumlu kullanıcılar için Hesabım (/hesabim) ile CSRF korumalı Çıkış (/cikis) eylemleri her kabukta korunur.',
            ],
            [
                'label' => 'Ana sayfa “Yakında” durumları ve kabuk uyumu',
                'detail' => 'Ana sayfa “Yakında” sütununda “İletişim” herkese açık /iletisim rotasına gider. “Hakkımızda” bu ekrandan yayımlanmış bir CMS sayfasına bağlanabilir; bağlanmamışken “Hakkımızda · Hazırlanıyor” kalır. “Yardım” hedefi İletişim ve Destek ekranındaki yardım sayfasından okunur; bağlanmamışken “Yardım · Hazırlanıyor” kalır. Diğer kabuklarda Yakında sütunu yoktur.',
            ],
        ];
    }
}
