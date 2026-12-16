# Yönetim arayüzü

Bu kabuk yalnız `/yonetim` ve onun altında açılan sayfalar içindir. Öğrenci, veli ve kurum panelleri aynı stylesheet’i yüklemez.

## Renk

Admin kabuğu `--adm-*` tokenlarını kullanır (`assets/styles/admin.css` başı): zemin `#F3F5FA`, yüzey `#FFFFFF`, çizgi `#E3E8F2`, metin `#0E1630`, ikincil `#5B6584`, ana `#3550E6` (hover `#2238B8`, soft `#E8ECFF`), oluşturma eylemi `#F26B3A`, başarı/uyarı/tehlike/nötr soft çiftleri. Grup renk aileleri: panel, people, campus, learn, media, qna, support, site, pay, safe, dev. Mevcut `--tl-*` referansları admin kökünde bu tokenlara bağlanır. Sayfa içine `style=""` yazılmaz. Renk, metinsiz durum anlatmaz; WCAG AA (4.5:1) korunur.

## Menü

`AdminNavBuilder` tek yetki ve sıra kaynağıdır. Şablon `is_granted` veya `ROLE_*` ile yeni menü kararı vermez. Sol menü açık renkli (beyaz zemin); gruplar `details/summary`, ton noktası ve öğe sayısı gösterir. “Menüde ara” istemci filtresidir (Stimulus `admin-nav`, Ctrl+K); JS yoksa menü aynen çalışır. Açık/kapalı gruplar `localStorage` ile hatırlanır; aktif sayfanın grubu her zaman açıktır. Geliştiriliyor grubu planlı öğeleri taşır ve soluk metin kullanır. İkon adı istekten okunmaz; `AdminIconCatalog` bilinmeyen adı `default` yapar.

Admin ödeme, webhook, uzlaştırma ve denetim bağlantısını görmez. SuperAdmin bu bağlantıları görür. İki rol de üyelik olmadan `/kurum` açamaz.

## Bileşenler

- `admin-sidebar` / `panel-sidebar`: marka, arama, ad, rol, tonlu gruplar, ana sayfa, hesabım, CSRF’li çıkış
- `admin-topbar`: beyaz, alt çizgi; 1024 px altında menü; breadcrumb ve baş harf
- `admin-metric`: gerçek sayım; renk ailesi ikon kutusu; bağlantısı olmayan kart tıklanabilir görünmez
- `admin-filters`: etiketli GET araç çubuğu ve aktif filtrede “Temizle”
- `admin-table` / `admin-table-wrap`: yatay kaydırma yalnız bu kapsayıcıda
- `admin-status`: Türkçe etiket ve varyant noktası (token soft zeminler)
- Butonlar min 44px; turuncu yalnız oluştur; birincil mavi; tehlike çerçeveli
- `empty-state` ve `admin-flash`
- Fontlar self-host: gövde Inter, başlık/metrik Space Grotesk (`assets/fonts/`, OFL)

## Eşikler

- 360 px: metrikler tek kolon, filtreler tek kolon
- 768 px: metrikler iki kolon
- 1024 px: sabit 17.5rem sidebar, çekmece kapalı
- 1280 px: metrikler dört kolon
- 1024 px altında çekmece Esc, “Menüyü kapat” ve bağlantı tıklamasıyla kapanır
- Alt gezinti builder’ın izin verdiği bağlantıları gösterir; Admin’de operasyon öğesi yoktur

## Durum etiketi

Domain değeri değişmez. `AdminStatusLabels` onu Türkçe metne ve `neutral`, `success`, `warning`, `danger` veya `limited` varyantına çevirir. Bilinmeyen değer “Bilinmiyor” olur ve sınıf olarak basılmaz.

## Yeni sayfa

1. `admin/layout.html.twig` uzat.
2. Menü gerekiyorsa izni `AdminAuthorization` ve kaydı `AdminNavBuilder` içine ekle.
3. İkonu allowlist’e ekle; şablona serbest ikon adı yazma.
4. Filtre GET kalsın, yeni parametre allowlist’e girsin.
5. Yazma formu POST, CSRF ve mevcut voter ile kalsın.
6. E-posta, UUID, storage key, ciphertext ve parola özetini listeye koyma.
7. `docs/browser-acceptance.md` içindeki ekran listesine sentetik görüntüyü ekle.

## Haberler listesi görsel referansı (8 Kasım 2026)

`/yonetim/haberler` başlık, kısa açıklama, `+ Yeni haber`, beyaz Haber listesi kartı ve ayrı Kategoriler kartından oluşur. Masaüstü tablo sütunları Başlık, Kategori, Durum, İşlemdir. Durum `admin-status` ile Türkçe metin ve renkli noktadır. Mobilde etiketli kartlar ve en az 44 px İncele hedefi vardır. Kategori kartı masaüstünde içerik yüksekliğindedir; mobilde listenin altındadır. Sayaç, filtre, sayfalama ve haber görseli yoktur. Liste en yeni 100 kayıttır. Oluşturma, düzenleme ve detay bu dilimde yeniden tasarlanmaz. CI ekranı canlı görsel kabul değildir.

## Haber oluşturma ve düzenleme görsel referansı (8 Kasım 2026)

`/yonetim/haberler/yeni` ve taslak `/yonetim/haberler/{id}/duzenle` aynı ortak form düzenini kullanır. Başlık Yeni haber veya Haberi düzenle’dir. Ana beyaz kartta mevcut düz metin alanları (başlık, özet, kategori, gövde) ve kısa yardım metinleri vardır. Birincil eylem taslak kaydı anlatır (Taslağı kaydet / Taslağı güncelle); yayın düğmesi yoktur. Sağda yalnız gerçek durum/yardım özeti vardır; masaüstünde ana kolon kadar uzamaz. Mobilde tek kolon ve en az 44 px eylem hedefleri vardır. Liste ve detay bu dilimde yeniden tasarlanmaz. CI ekranı canlı görsel kabul değildir.


## Haber detayı görsel referansı (9 Kasım 2026)

/yonetim/haberler/{id} gerçek haber başlığı, Türkçe durum etiketi, Listeye dön ve taslakta Haberi düzenle ile açılır. Ana beyaz kartta özet ve düz metin gövde (satır sonları korunur) vardır. İşlemler ayrı kartta yalnız mevcut sunucu kurallarına göre görünür. Yan özet kartında durum, kategori ve varsa yayın tarihi vardır; masaüstünde ana kolon kadar uzamaz. UUID ve slug kapalı Teknik bilgiler alanındadır. Mobil tek kolon ve en az 44 px eylem hedefleri vardır. Liste ve form bu dilimde yeniden tasarlanmaz. CI ekranı canlı görsel kabul değildir.

## Genel Bakış görsel referansı (21 Ekim 2026)

Üstte dört yatay ana sayaç; ders ve inceleme sayaçları içerik özetinde korunur. Altı öncelikli bölüm kartı kompakt başlar ve kendi alt bağlantılarını native details/summary ile açar. Kalan gruplar Tüm bölümleri göster altında ve bütün gruplar sol menüde erişilir. Karışık gruplar Kısmen hazır, yalnız geliştirme bağlantılı gruplar Geliştiriliyor olarak görünür. Sistem sağlığı ölçülmeden sağlık rozeti basılmaz. Başlıklar sans-serif, aktif menü turkuaz, ana oluşturma eylemi turuncudur. Görsel kontrol 1440/768/390 boyutlarında yapılır; CI ekranı production kabulünden ayrıdır. Açık Medya kartı pembe zeminli başlık ve üç tam bağlantılı mini karttır: Dokümanlar, Videolar, Medya ve depolama. Sıra ve adresler izinli mevcut bölüm girişleridir. Medya dışındaki bölüm kartları ve Tüm bölümleri göster grupları aynı kabuk düzenini kendi renk ailesiyle kullanır. Her alt bağlantı mevcut ikon, kısa açıklama ve gerçek durum etiketiyle tam karttır. Çalışan ekran kendi adresine, geliştirme aşamasındaki bölüm mevcut bölüm girişine gider. CI ekranı canlı görsel kabul değildir.
