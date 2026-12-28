import { Controller } from '@hotwired/stimulus';

// Kayıt formu: parola uzunluğu ve tekrar eşleşmesi için yalnız bilgi amaçlı gösterge.
// Kural sunucu tarafında PasswordPolicy ile denetlenir (en az 8 karakter).
export default class extends Controller {
    static targets = ['first', 'second', 'meter', 'text'];

    update() {
        const value = this.firstTarget.value;
        const repeat = this.hasSecondTarget ? this.secondTarget.value : '';
        const length = [...value].length;
        if (length === 0) {
            this.meterTarget.hidden = true;
            return;
        }
        let level = 1;
        let text = 'Kısa — en az 8 karakter kullan';
        if (length >= 8) {
            level = 2;
            text = 'Yeterli parola';
        }
        if (length >= 12) {
            level = 3;
            text = 'Güçlü parola';
        }
        if (length >= 16) {
            level = 4;
        }
        if (repeat.length > 0 && repeat !== value) {
            text += ' · tekrar eşleşmiyor';
        } else if (repeat.length > 0 && length >= 8) {
            text += ' · tekrar eşleşiyor';
        }
        this.meterTarget.hidden = false;
        this.meterTarget.dataset.level = String(level);
        this.textTarget.textContent = text;
    }
}
