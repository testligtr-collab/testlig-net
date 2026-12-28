import { Controller } from '@hotwired/stimulus';

// Uzun bir aktarımın bir sonraki parçasını kısa bir beklemeden sonra kendiliğinden gönderir.
export default class extends Controller {
    static values = { delay: { type: Number, default: 1500 } };

    connect() {
        this.timer = window.setTimeout(() => {
            if (this.element instanceof HTMLFormElement) {
                const button = this.element.querySelector('button[type="submit"]');
                if (button instanceof HTMLButtonElement) {
                    button.disabled = true;
                    button.textContent = 'Devam ediyor…';
                }
                this.element.requestSubmit();
            }
        }, this.delayValue);
    }

    disconnect() {
        window.clearTimeout(this.timer);
    }
}
