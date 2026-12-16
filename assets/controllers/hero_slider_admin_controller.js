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
        this.refresh();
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
                posNode.textContent = String(index + 1);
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
