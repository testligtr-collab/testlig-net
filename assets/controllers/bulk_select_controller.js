import { Controller } from '@hotwired/stimulus';

/* Toplu seçim: satırın kutusu o satırdaki bütün sınıfları seçer; seçili sayısını gösterir. */
export default class extends Controller {
    static targets = ['group', 'count'];

    connect() {
        this.count();
    }

    toggleGroup(event) {
        const row = event.target.closest('[data-bulk-select-target="group"]');
        if (!row) {
            return;
        }
        row.querySelectorAll('input[name="ders[]"]').forEach((box) => {
            box.checked = event.target.checked;
        });
        this.count();
    }

    count() {
        if (this.hasCountTarget) {
            this.countTarget.textContent = String(this.element.querySelectorAll('input[name="ders[]"]:checked').length);
        }
    }
}
