import { Controller } from '@hotwired/stimulus';

/* Panoya kopyalar: data-copy-text-text-value metnini yazar, düğme yazısını kısa süre "Kopyalandı" yapar. */
export default class extends Controller {
    static values = { text: String, done: { type: String, default: 'Kopyalandı' } };
    static targets = ['label'];

    async copy(event) {
        event.preventDefault();
        try {
            await navigator.clipboard.writeText(this.textValue);
        } catch (e) {
            return;
        }
        if (!this.hasLabelTarget) {
            return;
        }
        const original = this.labelTarget.textContent;
        this.labelTarget.textContent = this.doneValue;
        window.setTimeout(() => { this.labelTarget.textContent = original; }, 1800);
    }
}
