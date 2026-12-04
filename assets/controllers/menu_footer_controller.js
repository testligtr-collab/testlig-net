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
        'pagePicker',
        'pageRowTemplate',
        'aboutPicker',
    ];

    static values = {
        defaults: Object,
    };

    connect() {
        this.refreshAllGroups();
        this.refreshPickers();
    }

    addPageItem(event) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLElement) || !this.hasPageRowTemplateTarget) {
            return;
        }
        const groupKey = button.dataset.groupKey;
        const picker = this.pagePickerTargets.find((select) => select.dataset.groupKey === groupKey);
        const list = this.listTargets.find((node) => node.dataset.groupKey === groupKey);
        if (!(picker instanceof HTMLSelectElement) || !(list instanceof HTMLElement) || !groupKey) {
            return;
        }

        const option = picker.selectedOptions[0];
        const pageKey = picker.value;
        if (!option || !pageKey) {
            this.announce('Önce eklenecek sayfayı seçin.');
            picker.focus();
            return;
        }

        const existing = Array.from(list.children).some(
            (child) => child instanceof HTMLElement && child.dataset.itemKey === pageKey,
        );
        if (existing) {
            this.announce('Bu sayfa bu grupta zaten ekli; aynı sayfa aynı gruba ikinci kez eklenemez.');
            return;
        }

        const title = option.dataset.pageTitle ?? option.textContent?.trim() ?? 'Sayfa bağlantısı';
        const path = option.dataset.pagePath ?? '';
        const fragment = this.pageRowTemplateTarget.content.firstElementChild;
        if (!(fragment instanceof HTMLElement)) {
            return;
        }
        const row = fragment.cloneNode(true);
        row.dataset.groupKey = groupKey;
        row.dataset.itemKey = pageKey;
        row.dataset.itemLabel = title;
        row.dataset.testid = `menu-footer-row-${pageKey}`;

        const hidden = row.querySelector('input[type="hidden"]');
        if (hidden instanceof HTMLInputElement) {
            hidden.name = `groups[${groupKey}][]`;
            hidden.value = pageKey;
        }
        const titleNode = row.querySelector('.admin-menu-footer-row__title');
        if (titleNode instanceof HTMLElement) {
            titleNode.textContent = title;
        }
        const pathNode = row.querySelector('[data-page-path]');
        if (pathNode instanceof HTMLElement) {
            pathNode.textContent = path;
        }
        const keyNode = row.querySelector('[data-page-key]');
        if (keyNode instanceof HTMLElement) {
            keyNode.textContent = pageKey;
        }
        row.querySelectorAll('button').forEach((actionButton) => {
            if (actionButton.dataset.action?.includes('moveUp')) {
                actionButton.setAttribute('aria-label', `${title} bağlantısını yukarı taşı`);
            } else if (actionButton.dataset.action?.includes('moveDown')) {
                actionButton.setAttribute('aria-label', `${title} bağlantısını aşağı taşı`);
            } else if (actionButton.dataset.action?.includes('removeRow')) {
                actionButton.setAttribute('aria-label', `${title} bağlantısını kaldır`);
            }
        });

        list.appendChild(row);
        this.refreshGroup(list);
        picker.value = '';
        this.refreshPickers();
        this.markDirty();
        this.announce(`${title} bağlantısı grubun sonuna eklendi. Sıralayıp Düzeni kaydet düğmesiyle uygulayın.`);
    }

    removeRow(event) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLElement)) {
            return;
        }
        const row = button.closest('[data-menu-footer-target="row"]');
        const list = row?.closest('[data-menu-footer-target="list"]');
        if (!(row instanceof HTMLElement) || !(list instanceof HTMLElement)) {
            return;
        }

        const label = row.dataset.itemLabel ?? 'Sayfa bağlantısı';
        const groupKey = list.dataset.groupKey;
        row.remove();
        this.refreshGroup(list);
        this.refreshPickers();
        this.markDirty();
        this.announce(`${label} bağlantısı kaldırıldı. Uygulamak için Düzeni kaydet düğmesine basın.`);

        const picker = this.pagePickerTargets.find((select) => select.dataset.groupKey === groupKey);
        if (picker instanceof HTMLSelectElement) {
            picker.focus();
        }
    }

    refreshPickers() {
        this.pagePickerTargets.forEach((picker) => {
            if (!(picker instanceof HTMLSelectElement)) {
                return;
            }
            const groupKey = picker.dataset.groupKey;
            const list = this.listTargets.find((node) => node.dataset.groupKey === groupKey);
            const placed = new Set();
            if (list instanceof HTMLElement) {
                Array.from(list.children).forEach((child) => {
                    if (child instanceof HTMLElement && child.dataset.itemKey) {
                        placed.add(child.dataset.itemKey);
                    }
                });
            }
            Array.from(picker.options).forEach((option) => {
                if (option.value) {
                    option.disabled = placed.has(option.value);
                }
            });
        });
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

        if (this.hasAboutPickerTarget) {
            this.aboutPickerTarget.value = '';
        }

        this.listTargets.forEach((list) => {
            const groupKey = list.dataset.groupKey;
            if (!groupKey || !Array.isArray(this.defaultsValue[groupKey])) {
                return;
            }

            // Page placements are not part of the code defaults; loading defaults drops them
            // from the form so a following save restores the default layout completely.
            Array.from(list.children).forEach((child) => {
                if (child instanceof HTMLElement && typeof child.dataset.itemKey === 'string' && child.dataset.itemKey.startsWith('page:')) {
                    child.remove();
                }
            });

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

        this.refreshPickers();
        this.announce('Varsayılan üst menü ve alt bilgi değerleri forma yüklendi; sayfa bağlantıları formdan kaldırıldı. Uygulamak için Düzeni kaydet düğmesine basın.');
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
