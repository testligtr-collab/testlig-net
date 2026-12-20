import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['step', 'panel', 'side'];
    static values = { index: Number };

    connect() {
        this.show(this.indexValue || 1);
        this.element.addEventListener('click', (event) => {
            const target = event.target;
            if (target instanceof HTMLElement && target.closest('#test-editor button[type="submit"], #test-editor input[type="submit"]')) {
                this.reveal();
            }
        });
        this.element.querySelector('#test-editor')?.addEventListener('submit', () => {
            this.reveal();
        });
    }

    remove(event) {
        const row = event.currentTarget.closest('.tl-basket-row');
        if (!row) {
            return;
        }
        row.querySelectorAll('input').forEach((input) => {
            input.disabled = true;
        });
    }

    go(event) {
        const next = Number(event.params.step || 1);
        this.show(next);
    }

    reveal() {
        this.panelTargets.forEach((panel) => {
            panel.hidden = false;
        });
        this.sideTargets.forEach((panel) => {
            panel.hidden = false;
        });
    }

    show(index) {
        this.indexValue = index;
        this.panelTargets.forEach((panel) => {
            panel.hidden = Number(panel.dataset.step) !== index;
        });
        this.sideTargets.forEach((panel) => {
            const step = Number(panel.dataset.step);
            panel.hidden = step !== index && !(index === 3 && step === 1);
        });
        this.stepTargets.forEach((step) => {
            const stepIndex = Number(step.dataset.step);
            step.classList.toggle('is-current', stepIndex === index);
            step.classList.toggle('is-done', stepIndex < index);
        });
    }
}
