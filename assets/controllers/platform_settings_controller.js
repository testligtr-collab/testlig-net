import { Controller } from '@hotwired/stimulus';

const TONES = ['info', 'success', 'warning'];

export default class extends Controller {
    static targets = ['text', 'tone', 'preview', 'previewText'];

    connect () {
        this.update();
    }

    update () {
        if (!this.hasPreviewTarget) {
            return;
        }
        const text = this.hasTextTarget ? this.textTarget.value.trim() : '';
        if (this.hasPreviewTextTarget) {
            this.previewTextTarget.textContent = text !== '' ? text : 'Duyuru metni burada görünür.';
        }
        const tone = this.hasToneTarget && TONES.includes(this.toneTarget.value) ? this.toneTarget.value : 'info';
        TONES.forEach((name) => this.previewTarget.classList.toggle(`platform-banner--${name}`, name === tone));
    }
}