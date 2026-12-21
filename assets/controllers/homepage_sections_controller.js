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
        'visibilitySwitch',
        'liveStatus',
        'dirtyCount',
        'undoButton',
        'preview',
    ];

    static values = {
        defaults: Array,
    };

    connect() {
        this.element.classList.add('tl-switches-ready');
        this.initialState = this.captureState();
        this.draggedRow = null;
        this.refresh();
        this.updateChanges();
    }

    captureState() {
        return this.rowTargets.map((row) => {
            const select = row.querySelector('[data-homepage-sections-target="visibilitySelect"]');
            return {
                key: row.dataset.sectionKey ?? '',
                row,
                visibility: select instanceof HTMLSelectElement ? select.value : null,
            };
        });
    }

    toggleEdit(event) {
        const button = event.currentTarget;
        const row = button.closest('[data-homepage-sections-target="row"]');
        const panel = row?.querySelector('.tl-edit-panel');
        if (!(panel instanceof HTMLElement) || !(button instanceof HTMLElement)) {
            return;
        }
        const open = !panel.classList.contains('is-open');
        this.rowTargets.forEach((other) => {
            other.querySelector('.tl-edit-panel')?.classList.remove('is-open');
            other.querySelector('.tl-edit-toggle')?.setAttribute('aria-expanded', 'false');
        });
        panel.classList.toggle('is-open', open);
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    switchChanged(event) {
        const input = event.currentTarget;
        if (!(input instanceof HTMLInputElement)) {
            return;
        }
        const row = input.closest('[data-homepage-sections-target="row"]');
        const select = row?.querySelector('[data-homepage-sections-target="visibilitySelect"]');
        if (select instanceof HTMLSelectElement) {
            select.value = input.checked ? '1' : '0';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    visibilityChanged() {
        this.markDirty();
        this.updateChanges();
    }

    syncSwitches() {
        this.rowTargets.forEach((row) => {
            const select = row.querySelector('[data-homepage-sections-target="visibilitySelect"]');
            const toggle = row.querySelector('[data-homepage-sections-target="visibilitySwitch"]');
            if (select instanceof HTMLSelectElement) {
                const visible = select.value === '1';
                if (toggle instanceof HTMLInputElement) {
                    toggle.checked = visible;
                }
                row.classList.toggle('tl-home-row--hidden', !visible);
            }
        });
    }

    updateChanges() {
        this.syncSwitches();
        let count = 0;
        if (Array.isArray(this.initialState)) {
            const current = this.captureState();
            current.forEach((entry, index) => {
                const initial = this.initialState[index];
                const initialIndex = this.initialState.findIndex((item) => item.key === entry.key);
                if (!initial || initialIndex !== index || initial.visibility !== undefined && this.initialState[initialIndex]?.visibility !== entry.visibility) {
                    count += 1;
                }
            });
        }
        if (this.hasDirtyCountTarget) {
            this.dirtyCountTarget.textContent = `Yayınlanmamış değişiklik: ${count}`;
        }
        if (this.hasUndoButtonTarget) {
            this.undoButtonTarget.disabled = count === 0;
        }
        this.renderPreview();
    }

    renderPreview() {
        if (!this.hasPreviewTarget) {
            return;
        }
        this.previewTarget.replaceChildren();
        this.rowTargets.forEach((row) => {
            const select = row.querySelector('[data-homepage-sections-target="visibilitySelect"]');
            const visible = !(select instanceof HTMLSelectElement) || select.value === '1';
            const item = document.createElement('li');
            item.className = `tl-home-preview__item${visible ? '' : ' is-hidden'}${row.dataset.sectionKey === 'hero' ? ' is-hero' : ''}`;
            item.textContent = row.dataset.sectionTitle ?? row.dataset.sectionKey ?? '';
            this.previewTarget.appendChild(item);
        });
    }

    undo() {
        if (!Array.isArray(this.initialState) || !this.hasListTarget) {
            return;
        }
        this.initialState.forEach((entry) => {
            this.listTarget.appendChild(entry.row);
            const select = entry.row.querySelector('[data-homepage-sections-target="visibilitySelect"]');
            if (select instanceof HTMLSelectElement && entry.visibility !== null) {
                select.value = entry.visibility;
            }
        });
        this.refresh();
        this.updateChanges();
        this.announce('Form, sayfa açıldığındaki kayıtlı düzene döndürüldü.');
    }

    dragStart(event) {
        const row = event.currentTarget;
        if (!(row instanceof HTMLElement) || row.dataset.canReorder !== '1') {
            event.preventDefault();
            return;
        }
        this.draggedRow = row;
        row.classList.add('is-dragging');
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', row.dataset.sectionKey ?? '');
        }
    }

    dragOver(event) {
        const target = event.currentTarget;
        if (!(this.draggedRow instanceof HTMLElement) || !(target instanceof HTMLElement) || target.dataset.canReorder !== '1' || target === this.draggedRow) {
            return;
        }
        event.preventDefault();
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'move';
        }
        const rect = target.getBoundingClientRect();
        const after = event.clientY > rect.top + rect.height / 2;
        target.parentNode?.insertBefore(this.draggedRow, after ? target.nextElementSibling : target);
    }

    drop(event) {
        if (this.draggedRow instanceof HTMLElement) {
            event.preventDefault();
        }
    }

    dragEnd() {
        if (this.draggedRow instanceof HTMLElement) {
            const title = this.draggedRow.dataset.sectionTitle ?? 'Bölüm';
            this.draggedRow.classList.remove('is-dragging');
            this.refresh();
            const pos = this.draggedRow.querySelector('[data-homepage-sections-target="position"]')?.textContent?.trim() ?? '';
            this.announce(`${title} bölümü ${pos}. sıraya taşındı.`);
            this.markDirty();
            this.updateChanges();
        }
        this.draggedRow = null;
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
        this.updateChanges();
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
