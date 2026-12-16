import { Controller } from '@hotwired/stimulus';

/**
 * Keyboard-accessible row reordering and default reset for the homepage sections form.
 * Never submits separately; all edits are committed together on the single Save form POST.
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
        defaults: Array,
    };

    connect() {
        this.refresh();
    }

    moveUp(event) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const row = button.closest('[data-homepage-sections-target="row"]');
        if (!(row instanceof HTMLElement) || row.dataset.canReorder !== '1') {
            return;
        }
        const prev = this.findAdjacentReorderable(row, 'previous');
        if (!prev) {
            return;
        }
        this.listTarget.insertBefore(row, prev);
        this.refresh();
        const title = row.dataset.sectionTitle ?? row.dataset.sectionKey ?? 'Bölüm';
        const pos = row.querySelector('[data-homepage-sections-target="position"]')?.textContent?.trim() ?? '';
        this.announce(`${title} bölümü ${pos}. sıraya taşındı.`);
        this.markDirty();
        if (button.disabled) {
            const down = row.querySelector('[data-homepage-sections-target="moveDown"]');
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
        const row = button.closest('[data-homepage-sections-target="row"]');
        if (!(row instanceof HTMLElement) || row.dataset.canReorder !== '1') {
            return;
        }
        const next = this.findAdjacentReorderable(row, 'next');
        if (!next) {
            return;
        }
        this.listTarget.insertBefore(next, row);
        this.refresh();
        const title = row.dataset.sectionTitle ?? row.dataset.sectionKey ?? 'Bölüm';
        const pos = row.querySelector('[data-homepage-sections-target="position"]')?.textContent?.trim() ?? '';
        this.announce(`${title} bölümü ${pos}. sıraya taşındı.`);
        this.markDirty();
        if (button.disabled) {
            const up = row.querySelector('[data-homepage-sections-target="moveUp"]');
            if (up instanceof HTMLElement && !up.hasAttribute('disabled')) {
                up.focus();
            }
        } else {
            button.focus();
        }
    }

    resetToDefault() {
        if (!this.hasDefaultsValue || this.defaultsValue.length === 0) {
            return;
        }
        const rowsByKey = new Map();
        this.rowTargets.forEach((row) => {
            const key = row.dataset.sectionKey;
            if (key) {
                rowsByKey.set(key, row);
            }
        });

        this.defaultsValue.forEach((entry) => {
            if (!entry || typeof entry.key !== 'string') {
                return;
            }
            const row = rowsByKey.get(entry.key);
            if (!(row instanceof HTMLElement)) {
                return;
            }
            this.listTarget.appendChild(row);
            const select = row.querySelector('[data-homepage-sections-target="visibilitySelect"]');
            if (select instanceof HTMLSelectElement) {
                select.value = entry.visible ? '1' : '0';
            }
        });

        this.refresh();
        this.announce('Varsayılan sıra ve görünürlük değerleri forma yüklendi. Uygulamak için Düzeni kaydet düğmesine basın.');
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

    refresh() {
        const rows = this.rowTargets;
        const reorderable = rows.filter((row) => row.dataset.canReorder === '1');
        const firstReorderable = reorderable[0] ?? null;
        const lastReorderable = reorderable[reorderable.length - 1] ?? null;

        rows.forEach((row, index) => {
            const posNode = row.querySelector('[data-homepage-sections-target="position"]');
            if (posNode instanceof HTMLElement) {
                posNode.textContent = String(index + 1);
            }
            const upButton = row.querySelector('[data-homepage-sections-target="moveUp"]');
            if (upButton instanceof HTMLButtonElement) {
                upButton.disabled = row === firstReorderable;
            }
            const downButton = row.querySelector('[data-homepage-sections-target="moveDown"]');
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
