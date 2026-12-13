import { Controller } from '@hotwired/stimulus';

/**
 * Sekmeler gerçek bağlantılardır (JS yoksa sayfa yenilenir ve ilgili sekme açılır).
 * JS varsa bölümler arasında anında geçilir; tüm bölümler aynı formun içinde kaldığı için
 * gizli bölümlerdeki alanlar da gönderilir.
 */
export default class extends Controller {
    static targets = ['link', 'panel', 'field'];

    select(event) {
        const link = event.currentTarget;
        if (!(link instanceof HTMLAnchorElement)) {
            return;
        }
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button > 0) {
            return;
        }
        const panelId = link.dataset.tabPanel || '';
        const panel = this.panelTargets.find((candidate) => candidate.id === panelId);
        if (!panel) {
            return;
        }
        event.preventDefault();
        this.panelTargets.forEach((candidate) => {
            candidate.hidden = candidate !== panel;
        });
        this.linkTargets.forEach((candidate) => {
            if (candidate === link) {
                candidate.setAttribute('aria-current', 'page');
            } else {
                candidate.removeAttribute('aria-current');
            }
        });
        this.fieldTargets.forEach((field) => {
            field.value = link.dataset.tabId || field.value;
        });
        try {
            window.history.replaceState(null, '', link.getAttribute('href') || window.location.href);
        } catch {
            // Adres çubuğu güncellenemese de sekme çalışır.
        }
    }
}
