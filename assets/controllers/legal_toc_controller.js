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
            const link = document.createElement('button');
            link.type = 'button';
            link.textContent = heading.textContent;
            link.addEventListener('click', () => {
                const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                heading.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
                heading.setAttribute('tabindex', '-1');
                heading.focus({ preventScroll: true });
            });
            item.appendChild(link);
            list.appendChild(item);
        });
        toc.hidden = false;
    }
}
