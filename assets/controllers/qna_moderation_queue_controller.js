import { Controller } from '@hotwired/stimulus';

/**
 * J/K moves between moderation queue items only while focus is inside the queue.
 * Keys typed in inputs, selects, textareas or editable fields are ignored.
 */
export default class extends Controller {
    static targets = ['item'];

    connect() {
        this.onKeyDown = this.handleKey.bind(this);
        this.element.addEventListener('keydown', this.onKeyDown);
    }

    disconnect() {
        this.element.removeEventListener('keydown', this.onKeyDown);
    }

    handleKey(event) {
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        const target = event.target;
        if (target instanceof HTMLElement) {
            const tag = target.tagName;
            if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA' || target.isContentEditable) {
                return;
            }
            if (target.closest('form')) {
                return;
            }
        }

        const key = event.key.toLowerCase();
        if (key !== 'j' && key !== 'k') {
            return;
        }

        const items = this.itemTargets;
        if (items.length === 0) {
            return;
        }
        let index = items.findIndex((item) => item === document.activeElement || item.classList.contains('is-selected'));
        if (index < 0) {
            index = 0;
        }
        const nextIndex = key === 'j' ? Math.min(items.length - 1, index + 1) : Math.max(0, index - 1);
        const next = items[nextIndex];
        if (!(next instanceof HTMLAnchorElement) || nextIndex === index) {
            event.preventDefault();
            return;
        }
        event.preventDefault();
        next.focus();
        window.location.assign(next.href);
    }
}
