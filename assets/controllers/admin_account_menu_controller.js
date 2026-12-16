import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['button', 'menu'];

    connect() {
        this.onDocumentClick = (event) => {
            if (!(event.target instanceof Node) || this.element.contains(event.target)) {
                return;
            }
            this.close();
        };
        this.onKeydown = (event) => {
            if (event.key === 'Escape') {
                this.close();
            }
        };
        document.addEventListener('click', this.onDocumentClick);
        document.addEventListener('keydown', this.onKeydown);
    }

    disconnect() {
        document.removeEventListener('click', this.onDocumentClick);
        document.removeEventListener('keydown', this.onKeydown);
    }

    toggle(event) {
        event.preventDefault();
        if (!this.hasMenuTarget || !this.hasButtonTarget) {
            return;
        }
        const open = this.menuTarget.hidden;
        if (open) {
            this.open();
        } else {
            this.close();
        }
    }

    open() {
        if (!this.hasMenuTarget || !this.hasButtonTarget) {
            return;
        }
        this.menuTarget.hidden = false;
        this.buttonTarget.setAttribute('aria-expanded', 'true');
    }

    close() {
        if (!this.hasMenuTarget || !this.hasButtonTarget) {
            return;
        }
        this.menuTarget.hidden = true;
        this.buttonTarget.setAttribute('aria-expanded', 'false');
    }
}
