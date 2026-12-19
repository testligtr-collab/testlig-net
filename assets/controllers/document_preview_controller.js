import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['title', 'meta', 'open', 'row'];

    filter(event) {
        const status = event.params.status || '';
        this.element.querySelectorAll('.tl-doc-tabs .btn').forEach((tab) => {
            tab.classList.toggle('is-current', tab === event.currentTarget);
        });
        this.rowTargets.forEach((row) => {
            row.hidden = status !== '' && row.dataset.status !== status;
        });
    }

    show(event) {
        const row = event.currentTarget;
        if (!(row instanceof HTMLElement)) {
            return;
        }
        this.titleTarget.textContent = row.dataset.title || 'Doküman';
        this.metaTarget.textContent = [row.dataset.kind, row.dataset.size, row.dataset.status].filter(Boolean).join(' · ');
        if (row.dataset.href) {
            this.openTarget.href = row.dataset.href;
        }
    }
}
