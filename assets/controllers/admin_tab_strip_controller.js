import { Controller } from '@hotwired/stimulus';

/**
 * Mobil sekme şeridinde seçili sekmeyi görünür alana kaydırır.
 */
export default class extends Controller {
    connect() {
        const current = this.element.querySelector('[aria-current="page"], .active');
        if (!(current instanceof HTMLElement)) {
            return;
        }

        const strip = this.element.getBoundingClientRect();
        const tab = current.getBoundingClientRect();
        if (tab.left < strip.left || tab.right > strip.right) {
            this.element.scrollLeft += tab.left - strip.left - 8;
        }
    }
}
