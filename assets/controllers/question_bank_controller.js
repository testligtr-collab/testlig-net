import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['panel', 'body', 'status', 'edit'];

    async preview(event) {
        if (event.target instanceof HTMLElement && event.target.closest('a')) {
            return;
        }
        const button = event.currentTarget;
        if (!(button instanceof HTMLElement)) {
            return;
        }
        const url = button.dataset.previewUrl || '';
        const editUrl = button.dataset.editUrl || '';
        this.panelTarget.hidden = false;
        this.element.classList.add('is-preview-open');
        this.statusTarget.textContent = button.dataset.status || '';
        if (this.hasEditTarget && editUrl !== '') {
            this.editTarget.href = editUrl;
        }
        this.bodyTarget.innerHTML = '<p class="text-secondary mb-0">Önizleme yükleniyor…</p>';
        try {
            const response = await fetch(url, { headers: { Accept: 'text/html' }, credentials: 'same-origin' });
            if (!response.ok) {
                this.bodyTarget.innerHTML = '<p class="text-secondary mb-0">Önizleme açılamadı.</p>';
                return;
            }
            const html = await response.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const preview = doc.querySelector('[data-testid="question-preview"] .aui-qprev__body');
            const outcome = doc.querySelector('#question-relations-heading')?.closest('.card')?.querySelector('.datagrid');
            const wrap = document.createElement('div');
            if (outcome) {
                const path = document.createElement('p');
                path.className = 'text-secondary';
                path.textContent = Array.from(outcome.querySelectorAll('.datagrid-content')).slice(0, 2).map((node) => node.textContent.trim()).join(' · ');
                wrap.appendChild(path);
            }
            if (preview) {
                const clone = preview.cloneNode(true);
                clone.querySelectorAll('.aui-qchoices__answer').forEach((node) => node.remove());
                wrap.appendChild(clone);
            } else {
                wrap.innerHTML = '<p class="text-secondary mb-0">Önizleme bulunamadı.</p>';
            }
            this.bodyTarget.replaceChildren(wrap);
        } catch (error) {
            this.bodyTarget.innerHTML = '<p class="text-secondary mb-0">Önizleme açılamadı.</p>';
        }
    }

    close() {
        this.panelTarget.hidden = true;
        this.element.classList.remove('is-preview-open');
    }

    applyDifficulty(event) {
        const field = event.currentTarget;
        if (field instanceof HTMLSelectElement && field.form) {
            field.form.submit();
        }
    }
}
