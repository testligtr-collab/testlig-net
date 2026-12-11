import { Controller } from '@hotwired/stimulus';

const STORAGE_KEY = 'testlig.admin.nav.openGroup';

export default class extends Controller {
    static targets = ['search', 'group', 'link', 'toggle'];

    connect() {
        this.filtering = false;
        this.restoreOpenGroup();
        this.ensureCurrentGroupOpen();
        this.onKeydown = (event) => {
            if ((event.ctrlKey || event.metaKey) && (event.key === 'k' || event.key === 'K')) {
                if (!this.hasSearchTarget) {
                    return;
                }
                event.preventDefault();
                this.searchTarget.focus();
            }
        };
        document.addEventListener('keydown', this.onKeydown);
        this.filter();
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKeydown);
    }

    toggleGroup(event) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const group = button.closest('[data-admin-nav-target="group"]');
        if (!(group instanceof HTMLElement)) {
            return;
        }
        const panel = group.querySelector('.panel-nav-group__panel');
        const willOpen = button.getAttribute('aria-expanded') !== 'true';

        this.groupTargets.forEach((other) => {
            if (other === group) {
                return;
            }
            this.setGroupOpen(other, false);
        });
        this.setGroupOpen(group, willOpen);
        if (willOpen && group.id) {
            this.persistOpenGroup(group.id);
        }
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

        if (q !== '') {
            this.filtering = true;
            this.groupTargets.forEach((group) => {
                const visible = Array.from(group.querySelectorAll('[data-admin-nav-target="link"]'))
                    .some((link) => !link.hidden);
                group.classList.toggle('is-nav-group-empty', !visible);
                if (visible) {
                    this.setGroupOpen(group, true);
                }
            });
            return;
        }

        if (this.filtering) {
            this.filtering = false;
            this.groupTargets.forEach((group) => {
                group.classList.remove('is-nav-group-empty');
                this.setGroupOpen(group, false);
            });
            this.restoreOpenGroup();
            this.ensureCurrentGroupOpen();
        }
    }

    setGroupOpen(group, open) {
        const button = group.querySelector('[data-admin-nav-target="toggle"]');
        const panel = group.querySelector('.panel-nav-group__panel');
        if (button instanceof HTMLButtonElement) {
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        if (panel instanceof HTMLElement) {
            panel.hidden = !open;
        }
        group.classList.toggle('is-open', open);
    }

    persistOpenGroup(groupId) {
        try {
            window.localStorage.setItem(STORAGE_KEY, groupId);
        } catch {
            // localStorage may be unavailable; menu still works.
        }
    }

    restoreOpenGroup() {
        let openId = '';
        try {
            const raw = window.localStorage.getItem(STORAGE_KEY);
            if (typeof raw === 'string' && raw !== '') {
                openId = raw;
            }
        } catch {
            openId = '';
        }
        if (openId === '') {
            return;
        }
        this.groupTargets.forEach((group) => {
            this.setGroupOpen(group, group.id === openId);
        });
    }

    ensureCurrentGroupOpen() {
        const current = this.element.querySelector('[aria-current="page"]');
        if (!(current instanceof HTMLElement)) {
            return;
        }
        const group = current.closest('[data-admin-nav-target="group"]');
        if (!(group instanceof HTMLElement)) {
            return;
        }
        this.groupTargets.forEach((other) => {
            this.setGroupOpen(other, other === group);
        });
        if (group.id) {
            this.persistOpenGroup(group.id);
        }
    }
}