import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['grid', 'list', 'panel', 'title', 'provider', 'open', 'query'];

    connect() {
        this.grid();
    }

    grid() {
        if (this.hasGridTarget) {
            this.gridTarget.hidden = false;
        }
        if (this.hasListTarget) {
            this.listTarget.hidden = true;
        }
    }

    list() {
        if (this.hasGridTarget) {
            this.gridTarget.hidden = true;
        }
        if (this.hasListTarget) {
            this.listTarget.hidden = false;
        }
    }

    open(event) {
        const card = event.currentTarget;
        if (!(card instanceof HTMLElement) || !this.hasPanelTarget) {
            return;
        }
        event.preventDefault();
        this.panelTarget.hidden = false;
        this.element.classList.add('is-video-open');
        if (this.hasTitleTarget) {
            this.titleTarget.textContent = card.dataset.title || '';
        }
        if (this.hasProviderTarget) {
            this.providerTarget.textContent = card.dataset.provider || '';
        }
        if (this.hasOpenTarget && card.dataset.href) {
            this.openTarget.href = card.dataset.href;
        }
    }

    closePanel() {
        if (this.hasPanelTarget) {
            this.panelTarget.hidden = true;
        }
        this.element.classList.remove('is-video-open');
    }

    filter() {
        const query = this.hasQueryTarget ? this.queryTarget.value.trim().toLocaleLowerCase('tr') : '';
        this.element.querySelectorAll('[data-video-title]').forEach((node) => {
            if (!(node instanceof HTMLElement)) {
                return;
            }
            const title = (node.dataset.videoTitle || '').toLocaleLowerCase('tr');
            node.hidden = query !== '' && !title.includes(query);
        });
    }
}
