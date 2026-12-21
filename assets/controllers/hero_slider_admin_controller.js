import { Controller } from '@hotwired/stimulus';

/**
 * Slide list editing for the SuperAdmin hero slider form: add (up to the server
 * limit), remove, and keyboard-accessible reordering. Everything is submitted
 * once through the surrounding form; input names are renumbered from DOM order
 * after every structural change.
 */
export default class extends Controller {
    static targets = [
        'list',
        'row',
        'position',
        'liveStatus',
        'rowTemplate',
        'addButton',
    ];

    static values = {
        maxSlides: { type: Number, default: 3 },
    };

    connect() {
        this.draggedRow = null;
        this.refresh();
        this.rowTargets.forEach((row) => this.updatePreview(row));
    }

    editSlide(event) {
        const button = event.currentTarget;
        const row = button.closest('[data-hero-slider-admin-target="row"]');
        const panel = row?.querySelector('[data-hero-fields]');
        if (!(panel instanceof HTMLElement) || !(button instanceof HTMLElement)) {
            return;
        }
        const open = !panel.classList.contains('is-open');
        this.rowTargets.forEach((other) => {
            other.querySelector('[data-hero-fields]')?.classList.remove('is-open');
            other.querySelector('.tl-edit-toggle')?.setAttribute('aria-expanded', 'false');
        });
        panel.classList.toggle('is-open', open);
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            const title = row.querySelector('[data-field="title"]');
            if (title instanceof HTMLElement) {
                title.focus();
            }
        }
    }

    previewChanged(event) {
        const row = event.currentTarget.closest('[data-hero-slider-admin-target="row"]');
        if (row instanceof HTMLElement) {
            this.updatePreview(row);
        }
        this.markDirty();
    }

    updatePreview(row) {
        const title = row.querySelector('[data-field="title"]');
        const titleNode = row.querySelector('[data-hero-preview="title"]');
        if (title instanceof HTMLInputElement && titleNode instanceof HTMLElement) {
            titleNode.textContent = title.value.trim() !== '' ? title.value : 'Yeni slayt';
        }
        const target = row.querySelector('[data-field="button_target"]');
        const label = row.querySelector('[data-field="button_label"]');
        const buttonNode = row.querySelector('[data-hero-preview="button"]');
        const targetNode = row.querySelector('[data-hero-preview="target"]');
        if (target instanceof HTMLSelectElement) {
            const option = target.selectedOptions[0];
            const hasButton = target.value !== '';
            if (buttonNode instanceof HTMLElement) {
                buttonNode.hidden = !hasButton;
                const custom = label instanceof HTMLInputElement ? label.value.trim() : '';
                buttonNode.textContent = custom !== '' ? custom : (option?.textContent?.split(' (')[0]?.trim() || 'Düğme');
            }
            if (targetNode instanceof HTMLElement) {
                targetNode.textContent = hasButton ? (option?.textContent?.split(' (')[0]?.trim() || target.value) : 'Düğme yok';
            }
        }
    }

    dragStart(event) {
        const row = event.currentTarget;
        if (!(row instanceof HTMLElement)) {
            return;
        }
        if (event.target instanceof HTMLElement && event.target.closest('input, textarea, select, button')) {
            event.preventDefault();
            return;
        }
        this.draggedRow = row;
        row.classList.add('is-dragging');
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', 'slide');
        }
    }

    dragOver(event) {
        const target = event.currentTarget;
        if (!(this.draggedRow instanceof HTMLElement) || !(target instanceof HTMLElement) || target === this.draggedRow || !this.hasListTarget) {
            return;
        }
        event.preventDefault();
        const rect = target.getBoundingClientRect();
        const after = event.clientX > rect.left + rect.width / 2 || (Math.abs(event.clientY - (rect.top + rect.height / 2)) > rect.height / 2 && event.clientY > rect.top + rect.height / 2);
        this.listTarget.insertBefore(this.draggedRow, after ? target.nextElementSibling : target);
    }

    drop(event) {
        if (this.draggedRow instanceof HTMLElement) {
            event.preventDefault();
        }
    }

    dragEnd() {
        if (this.draggedRow instanceof HTMLElement) {
            this.draggedRow.classList.remove('is-dragging');
            this.refresh();
            this.markDirty();
            const pos = this.draggedRow.querySelector('[data-hero-slider-admin-target="position"]')?.textContent?.trim() ?? '';
            this.announce(`Slayt ${pos}. sıraya taşındı.`);
        }
        this.draggedRow = null;
    }

    addSlide() {
        if (!this.hasListTarget || !this.hasRowTemplateTarget) {
            return;
        }
        if (this.rowTargets.length >= this.maxSlidesValue) {
            this.announce(`Vitrin en fazla ${this.maxSlidesValue} slayt içerebilir.`);
            return;
        }

        const fragment = this.rowTemplateTarget.content.firstElementChild;
        if (!(fragment instanceof HTMLElement)) {
            return;
        }
        const row = fragment.cloneNode(true);
        this.listTarget.appendChild(row);
        this.refresh();
        this.markDirty();
        this.announce(`${this.rowTargets.length}. slayt eklendi. Başlık, görsel ve düğme hedefini doldurup tek kaydetme düğmesiyle uygulayın.`);

        const title = row.querySelector('[data-field="title"]');
        if (title instanceof HTMLElement) {
            title.focus();
        }
    }

    removeRow(event) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLElement)) {
            return;
        }
        const row = button.closest('[data-hero-slider-admin-target="row"]');
        if (!(row instanceof HTMLElement)) {
            return;
        }
        if (this.rowTargets.length <= 1) {
            this.announce('Vitrin boş bırakılamaz; en az bir slayt kalmalıdır. Varsayılan görünüme dönmek için “Varsayılana dön” işlemini kullanın.');
            return;
        }

        const index = this.rowTargets.indexOf(row);
        row.remove();
        this.refresh();
        this.markDirty();
        this.announce('Slayt kaldırıldı. Uygulamak için Düzeni kaydet düğmesine basın.');

        const fallback = this.rowTargets[Math.min(index, this.rowTargets.length - 1)];
        const focusTarget = fallback?.querySelector('[data-field="title"]') ?? (this.hasAddButtonTarget ? this.addButtonTarget : null);
        if (focusTarget instanceof HTMLElement) {
            focusTarget.focus();
        }
    }

    moveUp(event) {
        this.move(event, 'previous');
    }

    moveDown(event) {
        this.move(event, 'next');
    }

    move(event, direction) {
        const button = event.currentTarget;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const row = button.closest('[data-hero-slider-admin-target="row"]');
        if (!(row instanceof HTMLElement) || !this.hasListTarget) {
            return;
        }

        const sibling = direction === 'previous' ? row.previousElementSibling : row.nextElementSibling;
        if (!(sibling instanceof HTMLElement)) {
            return;
        }

        if (direction === 'previous') {
            this.listTarget.insertBefore(row, sibling);
        } else {
            this.listTarget.insertBefore(sibling, row);
        }
        this.refresh();
        this.markDirty();

        const pos = row.querySelector('[data-hero-slider-admin-target="position"]')?.textContent?.trim() ?? '';
        this.announce(`Slayt ${pos}. sıraya taşındı.`);

        if (button.disabled) {
            const fallback = row.querySelector(direction === 'previous'
                ? '[data-hero-slider-admin-target="moveDown"]'
                : '[data-hero-slider-admin-target="moveUp"]');
            if (fallback instanceof HTMLElement && !fallback.hasAttribute('disabled')) {
                fallback.focus();
                return;
            }
        }
        button.focus();
    }

    imageChanged(event) {
        const select = event.currentTarget;
        if (!(select instanceof HTMLSelectElement)) {
            return;
        }
        const row = select.closest('[data-hero-slider-admin-target="row"]');
        const thumb = row?.querySelector('[data-hero-slider-admin-target="thumb"]');
        const option = select.selectedOptions[0];
        if (thumb instanceof HTMLImageElement && option) {
            thumb.src = option.dataset.path ?? '';
        }
        this.markDirty();
    }

    refresh() {
        this.rowTargets.forEach((row, index) => {
            const posNode = row.querySelector('[data-hero-slider-admin-target="position"]');
            if (posNode instanceof HTMLElement) {
                posNode.textContent = `${index + 1}. slayt`;
            }
            row.querySelectorAll('[data-field]').forEach((field) => {
                if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement) {
                    field.name = `slides[${index}][${field.dataset.field}]`;
                }
            });
            const upButton = row.querySelector('[data-hero-slider-admin-target="moveUp"]');
            if (upButton instanceof HTMLButtonElement) {
                upButton.disabled = index === 0;
            }
            const downButton = row.querySelector('[data-hero-slider-admin-target="moveDown"]');
            if (downButton instanceof HTMLButtonElement) {
                downButton.disabled = index === this.rowTargets.length - 1;
            }
            const removeButton = row.querySelector('[data-hero-slider-admin-target="removeRow"]');
            if (removeButton instanceof HTMLButtonElement) {
                removeButton.disabled = this.rowTargets.length <= 1;
            }
        });

        if (this.hasAddButtonTarget) {
            this.addButtonTarget.disabled = this.rowTargets.length >= this.maxSlidesValue;
        }
        this.rowTargets.forEach((row) => this.updatePreview(row));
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
