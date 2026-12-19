import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['query', 'node'];

    filter() {
        const needle = (this.queryTarget.value || '').trim().toLocaleLowerCase('tr');
        this.nodeTargets.forEach((node) => {
            const label = (node.dataset.label || node.textContent || '').toLocaleLowerCase('tr');
            const match = needle === '' || label.includes(needle);
            node.hidden = !match && needle !== '' && !this.hasMatchingChild(node, needle);
            if (needle !== '' && node instanceof HTMLDetailsElement && match) {
                node.open = true;
            }
        });
    }

    hasMatchingChild(node, needle) {
        return Array.from(node.querySelectorAll('[data-label]')).some((child) => {
            const label = (child.dataset.label || '').toLocaleLowerCase('tr');
            return label.includes(needle);
        });
    }
}
