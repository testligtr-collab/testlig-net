import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = { key: String };

    connect () {
        try {
            if (window.localStorage.getItem(this.keyValue) === '1') {
                this.element.hidden = true;
            }
        } catch {
            // Storage unavailable: the banner simply stays visible.
        }
    }

    dismiss () {
        this.element.hidden = true;
        try {
            window.localStorage.setItem(this.keyValue, '1');
        } catch {
            // Storage unavailable: the banner returns on the next page.
        }
    }
}