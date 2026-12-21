import { Controller } from '@hotwired/stimulus';

/** Live Google preview and plain-text paragraph/list helpers for content editors. */
export default class extends Controller {
    static targets = ['title', 'description', 'url', 'titleInput', 'summaryInput', 'body', 'slugInput', 'seoTitle', 'seoDescription'];
    static values = { basePath: String, host: String };

    connect() {
        this.update();
    }

    update() {
        const seoTitle = this.hasSeoTitleTarget ? this.seoTitleTarget.value.trim() : '';
        const title = this.hasTitleInputTarget ? this.titleInputTarget.value.trim() : '';
        if (this.hasTitleTarget) {
            const shown = seoTitle !== '' ? seoTitle : (title !== '' ? title : 'Başlık');
            this.titleTarget.textContent = `${shown} | Testlig`;
        }

        const seoDescription = this.hasSeoDescriptionTarget ? this.seoDescriptionTarget.value.trim() : '';
        const summary = this.hasSummaryInputTarget ? this.summaryInputTarget.value.trim() : '';
        if (this.hasDescriptionTarget) {
            this.descriptionTarget.textContent = seoDescription !== '' ? seoDescription : (summary !== '' ? summary : 'Açıklama burada görünür.');
        }

        if (this.hasUrlTarget) {
            let slug = this.hasSlugInputTarget ? this.slugInputTarget.value.trim() : this.urlTarget.dataset.slug ?? '';
            if (slug === '' && title !== '' && this.hasSlugInputTarget) {
                slug = title.toLocaleLowerCase('tr-TR')
                    .replace(/ç/g, 'c').replace(/ğ/g, 'g').replace(/ı/g, 'i').replace(/ö/g, 'o').replace(/ş/g, 's').replace(/ü/g, 'u')
                    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
            }
            const host = this.hasHostValue ? this.hostValue : 'testlig.net';
            this.urlTarget.textContent = `${host} › ${this.basePathValue}${slug !== '' ? ` › ${slug}` : ''}`;
        }
    }

    insert(text, prefixLine = false) {
        if (!this.hasBodyTarget) {
            return;
        }
        const body = this.bodyTarget;
        const start = body.selectionStart ?? body.value.length;
        const end = body.selectionEnd ?? start;
        let insertion = text;
        if (prefixLine && start > 0 && body.value[start - 1] !== '\n') {
            insertion = `\n${text}`;
        }
        body.setRangeText(insertion, start, end, 'end');
        body.dispatchEvent(new Event('input', { bubbles: true }));
        body.focus();
    }

    paragraph() {
        this.insert('\n\n');
    }

    list() {
        this.insert('- ', true);
    }
}
