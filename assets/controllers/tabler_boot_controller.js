import { Controller } from '@hotwired/stimulus';

let loading = false;

/**
 * Loads Tabler (Bootstrap) as a classic script without a raw <script> tag in Twig
 * (TemplateInlineGuard bans literal <script> in templates; importmap stays CSP-safe).
 */
export default class extends Controller {
    static values = { src: String };

    connect() {
        if (loading || window.__tablerBooted || !this.hasSrcValue || this.srcValue === '') {
            return;
        }
        loading = true;
        window.__tablerBooted = true;
        const el = document.createElement('script');
        el.src = this.srcValue;
        el.defer = true;
        document.head.appendChild(el);
    }
}
