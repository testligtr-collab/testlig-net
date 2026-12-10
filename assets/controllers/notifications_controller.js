import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['button', 'panel'];

    connect() {
        this.boundKeydown = this.keydown.bind(this);
        document.addEventListener('keydown', this.boundKeydown);
        this.close();
    }

    disconnect() {
        document.removeEventListener('keydown', this.boundKeydown);
    }

    toggle() {
        const open = this.buttonTarget.getAttribute('aria-expanded') === 'true';
        if (open) {
            this.close();
        } else {
            this.open();
        }
    }

    open() {
        this.buttonTarget.setAttribute('aria-expanded', 'true');
        this.panelTarget.hidden = false;
        this.panelTarget.classList.add('is-open');
    }

    close(returnFocus = false) {
        this.buttonTarget.setAttribute('aria-expanded', 'false');
        this.panelTarget.hidden = true;
        this.panelTarget.classList.remove('is-open');
        if (returnFocus) {
            this.buttonTarget.focus();
        }
    }

    keydown(event) {
        if (event.key === 'Escape' && this.buttonTarget.getAttribute('aria-expanded') === 'true') {
            event.preventDefault();
            this.close(true);
        }
    }
}
