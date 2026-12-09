import { Controller } from '@hotwired/stimulus';

const STORAGE_KEY = 'testlig.admin.nav.openGroups';

export default class extends Controller {
    static targets = ['search', 'group', 'link'];

    connect() {
        this.restoreGroups();
        this.ensureCurrentGroupOpen();
        this.onKeydown = (event) => {
            if ((event.ctrlKey || event.metaKey) && (event.key === 'k' || event.key === 'K')) {
                if (!(this.hasSearchTarget)) {
                    return;
                }
                event.preventDefault();
                this.searchTarget.focus();
            }
        };
        document.addEventListener('keydown', this.onKeydown);
        this.groupTargets.forEach((group) => {
            group.addEventListener('toggle', this.persistGroups);
        });
        this.filter();
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKeydown);
        this.groupTargets.forEach((group) => {
            group.removeEventListener('toggle', this.persistGroups);
        });
    }

    filter() {
        if (!this.hasSearchTarget) {
            return;
        }
        const q = this.searchTarget.value.trim().toLocaleLowerCase('tr-TR');
        this.linkTargets.forEach((link) => {
            const label = (link.textContent || '').trim().toLocaleLowerCase('tr-TR');
            const match = q === '' || label.includes(q);
            link.hidden = !match;
            link.classList.toggle('is-nav-filtered-out', !match);
        });
        this.groupTargets.forEach((group) => {
            const visible = Array.from(group.querySelectorAll('[data-admin-nav-target="link"]'))
                .some((link) => !link.hidden);
            group.classList.toggle('is-nav-group-empty', q !== '' && !visible);
            if (q !== '' && visible) {
                group.open = true;
            }
        });
    }

    persistGroups = () => {
        try {
            const openIds = this.groupTargets
                .filter((group) => group.open)
                .map((group) => group.id)
                .filter(Boolean);
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(openIds));
        } catch {
            // localStorage may be unavailable; menu still works.
        }
    };

    restoreGroups() {
        let openIds = [];
        try {
            const raw = window.localStorage.getItem(STORAGE_KEY);
            if (raw) {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    openIds = parsed.filter((id) => typeof id === 'string');
                }
            }
        } catch {
            openIds = [];
        }
        this.groupTargets.forEach((group) => {
            if (openIds.includes(group.id)) {
                group.open = true;
            }
        });
    }

    ensureCurrentGroupOpen() {
        const current = this.element.querySelector('[aria-current="page"]');
        if (!(current instanceof HTMLElement)) {
            return;
        }
        const group = current.closest('details.panel-nav-group');
        if (group instanceof HTMLDetailsElement) {
            group.open = true;
        }
    }
}
