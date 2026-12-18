# Görev 64 — Kullanıcı panelleri Faz 2 rapor (PR A)

**Dal:** `feature/x10-panel-faz2`  
**Kapsam bu PR:** öğrenci + veli + ortak (hesap / bildirim / destek) + ortak `pui` CSS/partial  
**Kapsam dışı (PR B, A merge olmadan açılmayacak):** öğretmen kabuğu (ödev form/detay/teslim, sınıflar, profil, test sonuçları), kurum sayfaları, kullanılmayan `shw-*`/`hw-*`/`inst-*` CSS budaması

## Sayfa listesi

| Rol | Sayfa | Durum |
|-----|--------|--------|
| Öğrenci | Dersler / Ders / Ünite / Konu | yapıldı |
| Öğrenci | Testler / Tanıtım / Çözme / Sonuç / Geçmiş | yapıldı |
| Öğrenci | Ödevler / Ödev detayı | yapıldı |
| Öğrenci | Soru-Cevap liste / yeni / detay | yapıldı |
| Öğrenci | Profil | yapıldı |
| Veli | Bağlan / Çocuklar / Çocuk / Test sonuçları | yapıldı |
| Ortak | Hesabım (metin: salt okunur kalktı) | kısmi (pui kabuk yok; lede temiz) |
| Ortak | Bildirimler | yapıldı |
| Ortak | Destek liste / yeni / detay | yapıldı |
| Ortak | Parola değiştir | yapıldı |
| Öğretmen | tümü | yapılmadı → PR B |
| Kurum | tümü | yapılmadı → PR B |

## Teknik metin

- Hesabım: “salt okunur özeti” → “Hesabındaki bilgilerin özeti”
- Destek/bildirim tarihleri Twig `date(..., 'Europe/Istanbul')` ile formatlanır; kullanıcıya “Europe/Istanbul” yazısı gösterilmez
- Öğrenci ödev/QnA’da test uyumu için `shw-page` / `sqna-page` / `shw-pill--*` sınıf adları bırakıldı (görsel `pui-*`)

## CSS satır sayısı

| Dosya | Önce (main) | Sonra |
|-------|-------------|-------|
| `assets/styles/panel-ui.css` | 1215 | 1426 |
| portal/workspace `shw`/`hw` budama | — | PR B (hâlâ kullanılıyor) |

## Ekran görüntüleri

`ref/panel-sonra-faz2/` — 33 PNG (öğrenci dersler/testler/ödevler/soru-cevap/profil; veli çocuklar/bağlan/testler; ortak hesabım/bildirimler/destek × 1440 + 390 + 390-alt). Yerel `testlig-faz2` stack + `app:browser-acceptance:prepare`. CI/production kabulü değildir.

## Test / CI

- Bu dilimde PHPUnit/Playwright seçici uyarlaması öğretmen sayfalarına bırakıldı; öğrenci test id’leri (`#shw-body`, `data-testid=shw-*`) korundu.
- CI yeşili production kabulü değildir.

## Sonraki dilim (B)

Öğretmen ödev listesi (6. çizim) + form/detay/teslim; kurum sınıflar/davet/test; kullanılmayan eski CSS silme + satır tablosu; parola değiştir yüzeyi.
