import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['stem', 'options', 'solution'];

    connect() {
        this.refresh = this.refresh.bind(this);
        this.element.addEventListener('input', this.refresh);
        this.element.addEventListener('change', this.refresh);
        this.refresh();
        window.setTimeout(this.refresh, 0);
        window.setTimeout(this.refresh, 400);
    }

    disconnect() {
        this.element.removeEventListener('input', this.refresh);
        this.element.removeEventListener('change', this.refresh);
    }

    refresh() {
        const stem = this.element.querySelector('#question-stem');
        const solution = this.element.querySelector('#question-explanation');
        this.stemTarget.textContent = this.textOf(stem) || 'Soru metni';
        this.solutionTarget.textContent = this.textOf(solution);
        const rows = Array.from(this.element.querySelectorAll('.option-row'));
        this.optionsTarget.replaceChildren();
        rows.forEach((row, index) => {
            const item = document.createElement('li');
            const letter = String.fromCharCode(65 + index);
            const area = row.querySelector('textarea[name="options[]"]');
            item.textContent = letter + '  ' + (this.textOf(area) || 'Seçenek');
            const correct = row.querySelector('input[name="correct"]');
            if (correct instanceof HTMLInputElement && correct.checked) {
                item.classList.add('is-correct');
            }
            this.optionsTarget.appendChild(item);
        });
    }

    textOf(field) {
        if (!(field instanceof HTMLTextAreaElement)) {
            return '';
        }
        const surface = field.closest('[data-editor-field]')?.querySelector('[data-editor-surface]');
        const live = surface instanceof HTMLElement ? (surface.textContent || '').trim() : '';
        return live !== '' ? live : field.value.trim();
    }
}
