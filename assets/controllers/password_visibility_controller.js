import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'button'];

    toggle() {
        const visible = this.inputTarget.type === 'password';
        this.inputTarget.type = visible ? 'text' : 'password';
        this.buttonTarget.setAttribute('aria-pressed', visible ? 'true' : 'false');
        this.buttonTarget.setAttribute('aria-label', visible ? 'Parolayı gizle' : 'Parolayı göster');
        const showIcon = this.buttonTarget.querySelector('.auth-password__icon--show');
        const hideIcon = this.buttonTarget.querySelector('.auth-password__icon--hide');
        if (showIcon instanceof HTMLElement) {
            showIcon.hidden = visible;
        }
        if (hideIcon instanceof HTMLElement) {
            hideIcon.hidden = !visible;
        }
    }
}
