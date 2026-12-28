import { Controller } from '@hotwired/stimulus';

// Katalog ağacı araması: seçili dersin ünite ve konularında süzer; eşleşen konunun ünitesini açar.
export default class extends Controller {
    static targets = ['query', 'node'];

    filter() {
        const needle = (this.queryTarget.value || '').trim().toLocaleLowerCase('tr');
        this.nodeTargets.forEach((node) => {
            const label = (node.dataset.label || node.textContent || '').toLocaleLowerCase('tr');
            const match = needle === '' || label.includes(needle);
            const childMatch = needle !== '' && this.hasMatchingChild(node, needle);
            node.hidden = needle !== '' && !match && !childMatch;
            const details = node instanceof HTMLDetailsElement ? node : node.querySelector(':scope > details');
            if (details instanceof HTMLDetailsElement && childMatch) {
                details.open = true;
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
