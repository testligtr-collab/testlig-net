<?php

declare(strict_types=1);

namespace App\Service\Admin;

/**
 * Planned admin section entries. These are not completed product flows.
 *
 * @phpstan-type Section array{
 *     key: string,
 *     id: string,
 *     label: string,
 *     group: string,
 *     purpose: string,
 *     current: list<string>,
 *     missing: list<string>,
 *     next: string,
 *     related_route: string|null,
 *     related_label: string|null
 * }
 */
final class AdminSectionCatalog
{
    /**
     * @return list<Section>
     */
    public static function all(): array
    {
        return [
            self::entry('oyunlar', 'games', 'Eğitsel oyunlar', 'interactive', 'Eğitsel oyunları kataloglamak ve skoru tutmak.', [], ['Oyun kataloğu, çalıştırma ve skor yoktur.'], 'Oyunlar oyunlaştırmadan ayrı bir katalog olarak eklenecek.'),
            self::entry('canli-dersler', 'live_lessons', 'Canlı dersler', 'interactive', 'Canlı ders planlamak ve katılımı görmek.', [], ['Canlı ders, katılım ve kayıt yoktur.'], 'Canlı ders takvimi ve katılım kuralları sonra eklenecek.'),
            self::entry('rehberlik', 'guidance', 'Rehberlik', 'interactive', 'Rehberlik görüşmelerini ve notlarını yönetmek.', [], ['Rehberlik kaydı, görüşme ve gizlilik akışı yoktur.'], 'Rehberlik, öğrenci verisi kuralları netleşince eklenecek.'),
            self::entry('oyunlastirma', 'gamification', 'Oyunlaştırma', 'interactive', 'Puan, rozet ve ilerleme kurallarını yönetmek.', [], ['Puan, rozet ve liderlik yoktur.'], 'Oyunlaştırma, eğitsel oyun kataloğundan ayrı ele alınacak.'),
            self::entry('mesajlar', 'messages', 'Mesajlar', 'communication', 'İzinli mesajlaşmayı yönetmek.', [], ['Konuşma, kurum sınırı ve okundu durumu yoktur.'], 'Mesajlaşma destek talebinden ayrı kurulacak.'),
            self::entry('bildirimler', 'notifications', 'Bildirimler', 'communication', 'Bildirimleri ve tercihleri yönetmek.', [], ['Bildirim listesi, okundu durumu ve kanal tercihi yoktur.'], 'Bildirimler olay kaydından üretilecek.'),
            self::entry('trafik', 'traffic_ads', 'Trafik ve reklam', 'site', 'Site trafiğini ve reklam alanlarını yönetmek.', [], ['Ziyaret ölçümü ve reklam alanı yoktur. Çocuk mahremiyeti kararı açıktır.'], 'Trafik ve reklam, mahremiyet kararı verilmeden açılmayacak.'),
            self::entry('paketler', 'packages', 'Paketler ve teklifler', 'commerce', 'Satış paketlerini ve teklifleri yönetmek.', ['Ödeme denemeleri ayrı adreste izlenir.'], ['Paket, teklif ve fiyat ekranı yoktur.'], 'Paketler mevcut ödeme kaydının yerine geçmeden eklenecek.', 'app_admin_payments', 'Ödemeler'),
            self::entry('siparisler', 'orders', 'Siparişler', 'commerce', 'Siparişleri görmek ve durumunu izlemek.', ['Ödeme denemesi ayrı adreste durur.'], ['Sipariş listesi ve sipariş durumu yoktur.'], 'Siparişler ödeme denemesiyle karıştırılmadan eklenecek.', 'app_admin_payments', 'Ödemeler'),
            self::entry('kuponlar', 'coupons', 'Kupon ve kampanyalar', 'commerce', 'Kupon ve kampanya tanımlamak.', [], ['Kupon, kampanya ve indirim uygulaması yoktur.'], 'Kuponlar ödeme tutarını değiştiren kurallarla eklenecek.'),
            self::entry('sms', 'sms', 'SMS', 'integrations', 'SMS gönderimini ve sağlayıcı durumunu görmek.', [], ['SMS sağlayıcısı, şablon ve gönderim kaydı yoktur.'], 'SMS, mevcut e-posta doğrulamasının yerine geçmeden değerlendirilecek.'),
            self::entry('yapay-zeka', 'ai', 'AI', 'integrations', 'Yapay zeka sağlayıcısını ve kullanım sınırını yönetmek.', [], ['Sağlayıcı, kota ve üretim akışı yoktur.'], 'AI, uzman onayı olmadan içerik yayınlamayacak.'),
            self::entry('kimlik', 'identity_providers', 'Kimlik sağlayıcıları', 'integrations', 'Harici kimlik sağlayıcılarını yönetmek.', ['E-posta ve parola ile giriş mevcuttur.'], ['Harici sağlayıcı, misafir giriş ve katılım kodu yoktur.'], 'Kimlik sağlayıcıları mevcut e-posta girişini değiştirmeden eklenecek.'),
            self::entry('mobil-api', 'mobile_api', 'Mobil API durumu', 'integrations', 'Mobil API ve cihaz oturumunun durumunu görmek.', [], ['Mobil API, yenileme jetonu ve cihaz kaydı yoktur.'], 'Mobil API ortak sözleşme netleşince eklenecek.'),
            self::entry('operasyon', 'operations', 'Yedekleme ve operasyon durumu', 'system', 'Yedekleme ve operasyon durumunu görmek.', ['Sistem durumu ekranı servis özetini gösterir.', 'Denetim kaydı ayrı adrestedir.'], ['Yedekleme sonucu, geri yükleme ve operasyon görevi yoktur.'], 'Yedekleme durumu salt okunur bir özet olarak eklenecek.', 'app_admin_system', 'Sistem durumu'),
            self::entry('ayarlar', 'platform_settings', 'Platform ayarları', 'system', 'Özellik bayraklarını ve bakım modunu yönetmek.', [], ['Bu bölümde çalışan bir yönetim ekranı yok.'], 'Bayrak ve bakım modu ekranı ayrı dilimde eklenecek.'),
            self::entry('kvkk-talepleri', 'privacy_requests', 'KVKK veri talepleri', 'system', 'Dışa aktarma, anonimleştirme ve silme taleplerini yönetmek.', ['Kullanıcı yönetimi ayrı adrestedir.', 'Denetim kayıtları ayrı adrestedir.'], ['Bu bölümde çalışan bir yönetim ekranı yok.'], 'Talep kuyruğu kullanıcı yönetimine bağlanarak eklenecek.', 'app_admin_users', 'Kullanıcılar'),
            self::entry('api-istemcileri', 'api_clients', 'API istemcileri', 'integrations', 'API istemcilerini ve anahtarları yönetmek.', [], ['Bu bölümde çalışan bir yönetim ekranı yok.'], 'İstemci ve anahtar yönetimi mobil API sözleşmesiyle birlikte eklenecek.'),
            self::entry('duyurular', 'announcements', 'Duyurular', 'communication', 'Hedefli duyuru yayımlamak.', ['Bildirim merkezi kullanıcıya bildirim gösterir.'], ['Bu bölümde çalışan bir yönetim ekranı yok.'], 'Duyuru yayımı bildirim merkezine bağlanarak eklenecek.'),
            self::entry('kotuye-kullanim', 'abuse_protection', 'Kötüye kullanım', 'system', 'Fraud ve hız sınırı kayıtlarını izlemek.', ['Denetim kayıtları ayrı adrestedir.'], ['Bu bölümde çalışan bir yönetim ekranı yok.'], 'Operatör listesi ve işaretleme ayrı dilimde eklenecek.', 'app_admin_audit', 'Denetim kayıtları'),
            self::entry('superadmin-kurtarma', 'superadmin_recovery', 'SuperAdmin kurtarma', 'system', 'Kurtarma/rotasyon ve kritik işlemde çift onayı yönetmek.', [], ['Bu bölümde çalışan bir yönetim ekranı yok.'], 'Çift onay ve kurtarma adımları ayrı güvenlik diliminde eklenecek.'),
            self::entry('takvim-yoklama', 'calendar_attendance', 'Takvim ve yoklama', 'campus', 'Kurum takvimi, etkinlik ve yoklamayı yönetmek.', ['Sınıf listesi ayrı adrestedir.'], ['Bu bölümde çalışan bir yönetim ekranı yok.'], 'Takvim ve yoklama sınıf modeline bağlanarak eklenecek.', 'app_admin_classrooms', 'Sınıflar'),
        ];
    }

    /**
     * @return Section|null
     */
    public static function find(string $key): ?array
    {
        foreach (self::all() as $section) {
            if ($section['key'] === $key) {
                return $section;
            }
        }

        return null;
    }

    /**
     * @param list<string> $current
     * @param list<string> $missing
     *
     * @return Section
     */
    private static function entry(
        string $key,
        string $id,
        string $label,
        string $group,
        string $purpose,
        array $current,
        array $missing,
        string $next,
        ?string $relatedRoute = null,
        ?string $relatedLabel = null,
    ): array {
        return [
            'key' => $key,
            'id' => $id,
            'label' => $label,
            'group' => $group,
            'purpose' => $purpose,
            'current' => $current,
            'missing' => $missing,
            'next' => $next,
            'related_route' => $relatedRoute,
            'related_label' => $relatedLabel,
        ];
    }
}
