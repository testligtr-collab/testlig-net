# Görev 64 — Kullanıcı panelleri Faz 2 rapor (PR A + Claude incelemesi)

**Dal:** `feature/x10-panel-faz2`  
**PR:** https://github.com/testligtr-collab/testlig-net/pull/293  
**Kapsam bu PR:** öğrenci + veli + ortak  
**Kapsam dışı (PR B):** öğretmen + kurum + eski CSS budama

## Claude incelemesi (#293) düzeltmeleri

1. **Ödev tablosu:** `tr.shw-item` portal.css `display:flex` ile bozuluyordu → `panel-ui.css` içinde `table-row` / `table-cell` + `table-layout: fixed` + `overflow-wrap: anywhere`.
2. **390-alt sticky:** `.pui-shell` `overflow-x: clip` sticky’yi kırıyordu → kaldırıldı; topbar sticky + bottom-nav fixed pekiştirildi.
3. **Hesabım:** tam `pui-page` / `pui-card` / rol düğmeleri; turkuaz sol çizgi ve gri kutular panel kabuğunda override.
4. **Destek:** `.page.page--wide` kart sarmalayıcı kalktı; boş durumda üst CTA gizli (yalnız empty-state düğmesi).
5. **Detay ekranları:** ödev detay, konu, test tanıtım, veli çocuk, destek detay eklendi; test sonucu / soru detayı tohumda yoksa raporda işaretlenir.
6. **Dersler → Derslerim.**

## Sayfa listesi

| Rol | Sayfa | Durum |
|-----|--------|--------|
| Öğrenci | Derslerim / Ders / Ünite / Konu | yapıldı |
| Öğrenci | Testler / Tanıtım / Çözme / Sonuç / Geçmiş | liste+tanıtım yapıldı; tamamlanmış deneme tohumu olmadığı için sonuç PNG yok |
| Öğrenci | Ödevler / Ödev detayı | yapıldı |
| Öğrenci | Soru-Cevap liste / yeni / detay | yapıldı (detay seed ile) |
| Öğrenci | Profil | yapıldı |
| Veli | Bağlan / Çocuklar / Çocuk / Testler | yapıldı |
| Ortak | Hesabım / Parola / Bildirim / Destek liste+detay | yapıldı |

## CSS

| Dosya | Önce (main) | Sonra |
|-------|-------------|-------|
| `panel-ui.css` | 1215 | ~1700+ (Faz 2 + inceleme) |

## Ekranlar

`ref/panel-sonra-faz2/` ve ana kopya `C:\xampp\htdocs\testlig-net\.cursor\tasks\ref\panel-sonra-faz2\` (üzerine yazıldı).

## CI uyumu (Claude sonrası)

Inline `style=` kaldırıldı (`pui-body-copy` / `pui-actions--between` / `pui-list-cards--stack`). Destek: `support-empty`, `yazmayın`, `support-row` yalnız masaüstü. Ödev/QnA boş metin noktaları; `actionLabel`; katalog hook sınıfları; Playwright Hesabım lede + admin-homework `.pui-table .shw-item`.

## Not

Merge yok. PR B yok. CI/production kabulü ayrı.
