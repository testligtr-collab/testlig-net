import { Controller } from '@hotwired/stimulus';

/**
 * Manual hero slide switching for visitors.
 *
 * The first slide is server-rendered visible and the controls stay hidden until
 * this controller connects, so the hero (including its first call-to-action)
 * works with JavaScript disabled. There is no auto-rotation and switching never
 * moves keyboard focus; hidden slides keep their links out of the tab order via
 * the `hidden` attribute.
 */
export default class extends Controller {
    static targets = [
        'slide',
        'controls',
        'dot',
        'position',
    ];

    connect() {
        this.index = 0;
        if (this.slideTargets.length > 1 && this.hasControlsTarget) {
            this.controlsTarget.hidden = false;
        }
        this.show(0);
    }

    next() {
        if (this.slideTargets.length > 0) {
            this.show((this.index + 1) % this.slideTargets.length);
        }
    }

    prev() {
        if (this.slideTargets.length > 0) {
            this.show((this.index - 1 + this.slideTargets.length) % this.slideTargets.length);
        }
    }

    goTo(event) {
        const raw = event.currentTarget instanceof HTMLElement ? event.currentTarget.dataset.index : undefined;
        const target = Number.parseInt(raw ?? '', 10);
        if (Number.isInteger(target)) {
            this.show(target);
        }
    }

    show(index) {
        if (this.slideTargets.length === 0) {
            return;
        }

        this.index = Math.max(0, Math.min(index, this.slideTargets.length - 1));
        this.slideTargets.forEach((slide, i) => {
            slide.hidden = i !== this.index;
        });
        this.dotTargets.forEach((dot, i) => {
            if (i === this.index) {
                dot.setAttribute('aria-current', 'true');
            } else {
                dot.removeAttribute('aria-current');
            }
            dot.classList.toggle('is-active', i === this.index);
        });
        if (this.hasPositionTarget) {
            this.positionTarget.textContent = `Slayt ${this.index + 1} / ${this.slideTargets.length}`;
        }
    }
}
