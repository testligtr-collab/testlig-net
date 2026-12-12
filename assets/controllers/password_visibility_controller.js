import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'toggle'];

    toggle () {
        const input = this.inputTarget;
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        this.toggleTarget.setAttribute('aria-pressed', show ? 'true' : 'false');
        this.toggleTarget.setAttribute('aria-label', show ? 'Şifreyi gizle' : 'Şifreyi göster');
        this.toggleTarget.textContent = show ? 'Gizle' : 'Göster';
    }
}
