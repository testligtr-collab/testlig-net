import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['toggle', 'menuButton', 'sidebar'];
    static classes = ['collapsed'];
    static values = { railQuery: String };

    connect() {
        this.onKeydown = (event) => {
            if (event.key === 'Escape' && this.element.classList.contains('is-nav-open')) {
                this.closeMenu();
            }
        };
        this.onResize = () => {
            if (this.hasRailQueryValue && this.railQueryValue !== '' && !window.matchMedia(this.railQueryValue).matches) {
                this.element.classList.remove('is-nav-open');
                this.setMenuExpanded(false);
            }
        };
        document.addEventListener('keydown', this.onKeydown);
        window.addEventListener('resize', this.onResize);
        this.placeNav();
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKeydown);
        window.removeEventListener('resize', this.onResize);
    }

    toggle() {
        const collapsed = this.element.classList.toggle(this.collapsedClass);
        if (this.hasToggleTarget) {
            this.toggleTarget.setAttribute('aria-pressed', collapsed ? 'true' : 'false');
            const label = collapsed ? this.toggleTarget.dataset.labelExpand : this.toggleTarget.dataset.labelCollapse;
            if (label) {
                this.toggleTarget.setAttribute('aria-label', label);
                this.toggleTarget.setAttribute('title', label);
            } else {
                this.toggleTarget.textContent = collapsed ? 'Kenar çubuğunu genişlet' : 'Kenar çubuğunu daralt';
            }
        }
    }

    menu(event) {
        const open = this.element.classList.toggle('is-nav-open');
        this.setMenuExpanded(open);
        if (open) {
            const first = this.sidebar()?.querySelector('a');
            if (first instanceof HTMLElement) {
                first.focus({ preventScroll: true });
            }
        }
        event.preventDefault();
    }

    closeMenu() {
        if (!this.element.classList.contains('is-nav-open')) {
            return;
        }
        this.element.classList.remove('is-nav-open');
        this.setMenuExpanded(false);
        const trigger = this.menuTrigger();
        if (trigger instanceof HTMLElement) {
            trigger.focus();
        }
    }

    placeNav() {
        const nav = this.element.querySelector('.panel-sidebar__nav, .pnl-sidebar__nav');
        if (!(nav instanceof HTMLElement)) {
            return;
        }
        nav.scrollTop = 0;
        const current = nav.querySelector('[aria-current="page"]');
        if (!(current instanceof HTMLElement)) {
            return;
        }
        const navBox = nav.getBoundingClientRect();
        const linkBox = current.getBoundingClientRect();
        if (linkBox.top < navBox.top) {
            nav.scrollTop += linkBox.top - navBox.top;
        } else if (linkBox.bottom > navBox.bottom) {
            nav.scrollTop += linkBox.bottom - navBox.bottom;
        }
    }

    setMenuExpanded(open) {
        const trigger = this.menuTrigger();
        if (trigger instanceof HTMLElement) {
            trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    menuTrigger() {
        return this.hasMenuButtonTarget ? this.menuButtonTarget : this.element.querySelector('.admin-menu-btn');
    }

    sidebar() {
        return this.hasSidebarTarget ? this.sidebarTarget : this.element.querySelector('.panel-sidebar');
    }
}
