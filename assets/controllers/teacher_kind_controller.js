import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['branch', 'classGrades', 'branchGrades'];

    change() {
        const classroom = this.element.querySelector('input[name="teaching_kind"][value="sinif"]')?.checked === true;
        this.toggle(this.branchTarget, !classroom);
        this.toggle(this.branchGradesTarget, !classroom);
        this.toggle(this.classGradesTarget, classroom);
    }

    toggle(section, visible) {
        section.hidden = !visible;
        section.querySelectorAll('input').forEach((input) => {
            input.disabled = !visible;
        });
    }
}
