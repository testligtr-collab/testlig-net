import { Controller } from '@hotwired/stimulus';

/* Public header closes the drawer at ≥1024px. Panel shells override via
   data-mobile-nav-desktop-query-value to match panels.css (<768 bottom tabs). */
const DESKTOP_MQ = '(min-width: 1024px)';

export default class extends Controller {
    static targets = ['button', 'drawer'];
    static values = { desktopQuery: { type: String, default: DESKTOP_MQ } };

    connect() {
        this.onKeydown = this.onKeydown.bind(this);
        this.onResize = this.onResize.bind(this);
        document.addEventListener('keydown', this.onKeydown);
        window.addEventListener('resize', this.onResize);
        this.close({ restoreFocus: false });
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKeydown);
        window.removeEventListener('resize', this.onResize);
    }

    toggle() {
        if (this.isOpen()) {
            this.close({ restoreFocus: true });
        } else {
            this.open();
        }
    }

    open() {
        this.buttonTarget.setAttribute('aria-expanded', 'true');
        this.drawerTarget.hidden = false;
        this.drawerTarget.classList.add('is-open');
    }

    close({ restoreFocus = false } = {}) {
        this.buttonTarget.setAttribute('aria-expanded', 'false');
        this.drawerTarget.hidden = true;
        this.drawerTarget.classList.remove('is-open');
        if (restoreFocus) {
            this.buttonTarget.focus();
        }
    }

    closeOnNavigate(event) {
        if (event.target.closest('a')) {
            this.close({ restoreFocus: false });
        }
    }

    onKeydown(event) {
        if (event.key === 'Escape' && this.isOpen()) {
            this.close({ restoreFocus: true });
        }
    }

    onResize() {
        if (window.matchMedia(this.desktopQueryValue).matches && this.isOpen()) {
            this.close({ restoreFocus: false });
        }
    }

    isOpen() {
        return this.buttonTarget.getAttribute('aria-expanded') === 'true';
    }
}
