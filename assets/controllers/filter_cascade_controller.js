import { Controller } from '@hotwired/stimulus';

// Rapor süzgecinde üst seçim (il, ders, ünite) değişince alt listeyi doldurmak için formu gönderir.
// Eski alt seçimler (ör. başka ilin ilçesi) gönderilmeden önce temizlenir.
export default class extends Controller {
    apply(event) {
        const select = event.target;
        if (!(select instanceof HTMLSelectElement) || !(this.element instanceof HTMLFormElement)) {
            return;
        }
        (select.dataset.cascadeClears || '').split(' ').filter(Boolean).forEach((name) => {
            const child = this.element.elements.namedItem(name);
            if (child instanceof HTMLSelectElement) {
                child.value = '';
            }
        });
        this.element.requestSubmit();
    }
}
