import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'item'];

    filter() {
        if (!this.hasInputTarget) {
            return;
        }
        const term = this.key(this.inputTarget.value.trim());
        this.itemTargets.forEach((item) => {
            item.hidden = term !== '' && !this.key(item.dataset.treeName || '').includes(term);
        });
    }

    key(value) {
        return value.replace(/İ/g, 'i').replace(/I/g, 'ı').toLocaleLowerCase('tr');
    }
}
