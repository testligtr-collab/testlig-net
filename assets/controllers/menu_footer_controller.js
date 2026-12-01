import { Controller } from '@hotwired/stimulus';

/**
 * Keyboard-accessible within-group item reordering and default form reset for Menu & Footer.
 * Reordering stays strictly scoped within each group's list and never submits separately.
 */
export default class extends Controller {
    static targets = [
        'list',
        'row',
        'position',
        'moveUp',
        'moveDown',
        'visibilitySelect',
        'liveStatus',
    ];

    static values = {
        defaults: Object,
    };

    connect() {
        this.refreshAllGroups();
    }

    moveUp(event) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const row = button.closest('[data-menu-footer-target="row"]');
        const list = row?.closest('[data-menu-footer-target="list"]');
        if (!(row instanceof HTMLElement) || !(list instanceof HTMLElement) || row.dataset.canReorder !== '1') {
            return;
        }

        const prev = this.findAdjacentReorderable(row, 'previous');
        if (!prev) {
            return;
        }

        list.insertBefore(row, prev);
        this.refreshGroup(list);

        const label = row.dataset.itemLabel ?? row.dataset.itemKey ?? 'Bağlantı';
        const pos = row.querySelector('[data-menu-footer-target="position"]')?.textContent?.trim() ?? '';
        this.announce(`${label} bağlantısı grup içinde ${pos}. sıraya taşındı.`);
        this.markDirty();

        if (button.disabled) {
            const down = row.querySelector('[data-menu-footer-target="moveDown"]');
            if (down instanceof HTMLElement && !down.hasAttribute('disabled')) {
                down.focus();
            }
        } else {
            button.focus();
        }
    }

    moveDown(event) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const row = button.closest('[data-menu-footer-target="row"]');
        const list = row?.closest('[data-menu-footer-target="list"]');
        if (!(row instanceof HTMLElement) || !(list instanceof HTMLElement) || row.dataset.canReorder !== '1') {
            return;
        }

        const next = this.findAdjacentReorderable(row, 'next');
        if (!next) {
            return;
        }

        list.insertBefore(next, row);
        this.refreshGroup(list);

        const label = row.dataset.itemLabel ?? row.dataset.itemKey ?? 'Bağlantı';
        const pos = row.querySelector('[data-menu-footer-target="position"]')?.textContent?.trim() ?? '';
        this.announce(`${label} bağlantısı grup içinde ${pos}. sıraya taşındı.`);
        this.markDirty();

        if (button.disabled) {
            const up = row.querySelector('[data-menu-footer-target="moveUp"]');
            if (up instanceof HTMLElement && !up.hasAttribute('disabled')) {
                up.focus();
            }
        } else {
            button.focus();
        }
    }

    resetToDefault() {
        if (!this.hasDefaultsValue || typeof this.defaultsValue !== 'object') {
            return;
        }

        this.listTargets.forEach((list) => {
            const groupKey = list.dataset.groupKey;
            if (!groupKey || !Array.isArray(this.defaultsValue[groupKey])) {
                return;
            }

            const rowsByKey = new Map();
            Array.from(list.children).forEach((child) => {
                if (child instanceof HTMLElement && child.dataset.itemKey) {
                    rowsByKey.set(child.dataset.itemKey, child);
                }
            });

            this.defaultsValue[groupKey].forEach((entry) => {
                if (!entry || typeof entry.key !== 'string') {
                    return;
                }
                const row = rowsByKey.get(entry.key);
                if (!(row instanceof HTMLElement)) {
                    return;
                }
                list.appendChild(row);
                const select = row.querySelector('[data-menu-footer-target="visibilitySelect"]');
                if (select instanceof HTMLSelectElement) {
                    select.value = entry.visible ? '1' : '0';
                }
            });

            this.refreshGroup(list);
        });

        this.announce('Varsayılan üst menü ve alt bilgi değerleri forma yüklendi. Uygulamak için Düzeni kaydet düğmesine basın.');
        this.markDirty();
    }

    findAdjacentReorderable(row, direction) {
        let cursor = direction === 'previous' ? row.previousElementSibling : row.nextElementSibling;
        while (cursor instanceof HTMLElement) {
            if (cursor.dataset.canReorder === '1') {
                return cursor;
            }
            cursor = direction === 'previous' ? cursor.previousElementSibling : cursor.nextElementSibling;
        }

        return null;
    }

    refreshAllGroups() {
        this.listTargets.forEach((list) => this.refreshGroup(list));
    }

    refreshGroup(list) {
        const rows = Array.from(list.children).filter(
            (node) => node instanceof HTMLElement && node.dataset.menuFooterTarget === 'row',
        );
        const reorderable = rows.filter((row) => row.dataset.canReorder === '1');
        const firstReorderable = reorderable[0] ?? null;
        const lastReorderable = reorderable[reorderable.length - 1] ?? null;

        rows.forEach((row, index) => {
            const posNode = row.querySelector('[data-menu-footer-target="position"]');
            if (posNode instanceof HTMLElement) {
                posNode.textContent = String(index + 1);
            }
            const upButton = row.querySelector('[data-menu-footer-target="moveUp"]');
            if (upButton instanceof HTMLButtonElement) {
                upButton.disabled = row === firstReorderable;
            }
            const downButton = row.querySelector('[data-menu-footer-target="moveDown"]');
            if (downButton instanceof HTMLButtonElement) {
                downButton.disabled = row === lastReorderable;
            }
        });
    }

    announce(message) {
        if (this.hasLiveStatusTarget) {
            this.liveStatusTarget.textContent = message;
        }
    }

    markDirty() {
        this.element.dataset.dirty = '1';
    }
}
