import { Controller } from '@hotwired/stimulus';

/* Yasal metinlerde h2 başlıklarından "Bu sayfada" içindekiler listesi kurar. */
export default class extends Controller {
    static targets = ['body', 'toc', 'list'];

    connect() {
        const toc = document.querySelector('[data-legal-toc-target="toc"]');
        const list = toc ? toc.querySelector('ol') : null;
        if (!this.hasBodyTarget || !list) {
            return;
        }
        const headings = Array.from(this.bodyTarget.querySelectorAll('h2'));
        if (headings.length < 2) {
            return;
        }
        headings.forEach((heading, index) => {
            if (!heading.id) {
                heading.id = `bolum-${index + 1}`;
            }
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.href = `#${heading.id}`;
            link.textContent = heading.textContent;
            item.appendChild(link);
            list.appendChild(item);
        });
        toc.hidden = false;
    }
}
