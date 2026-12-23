import { Controller } from '@hotwired/stimulus';

/*
 * Interactive player page: listens for the sandboxed engine's result message and,
 * for a signed-in student, posts it to the result endpoint. The iframe has an opaque
 * origin, so the message is accepted only when it comes from this page's own frame.
 */
const LIMITS = [['correct', 200], ['wrong', 200], ['durationSec', 7200], ['bestStreak', 200]];

export default class extends Controller {
    connect() {
        this.frame = this.element.querySelector('[data-interactive-frame]');
        this.status = this.element.querySelector('[data-interactive-status]');
        this.fullscreen = this.element.querySelector('[data-interactive-fullscreen]');
        this.onMessage = this.onMessage.bind(this);
        this.onFullscreen = this.onFullscreen.bind(this);
        window.addEventListener('message', this.onMessage);
        if (this.fullscreen) {
            this.fullscreen.addEventListener('click', this.onFullscreen);
        }
    }

    disconnect() {
        window.removeEventListener('message', this.onMessage);
        if (this.fullscreen) {
            this.fullscreen.removeEventListener('click', this.onFullscreen);
        }
    }

    onFullscreen() {
        if (this.frame && this.frame.requestFullscreen) {
            this.frame.requestFullscreen();
        }
    }

    show(message) {
        if (!this.status) {
            return;
        }
        this.status.hidden = false;
        this.status.textContent = message;
    }

    onMessage(event) {
        if (!this.frame || event.source !== this.frame.contentWindow) {
            return;
        }
        const data = event.data;
        if (!data || typeof data !== 'object' || data.type !== 'testlig:game-result') {
            return;
        }
        const saveUrl = this.element.getAttribute('data-save-url') || '';
        if (this.element.getAttribute('data-guest') === '1' || !saveUrl) {
            return;
        }
        const score = Number(data.score);
        if (!Number.isInteger(score) || score < 0 || score > 100000) {
            return;
        }
        const body = new URLSearchParams();
        body.set('_token', this.element.getAttribute('data-csrf') || '');
        body.set('score', String(score));
        for (const [key, max] of LIMITS) {
            if (data[key] === undefined || data[key] === null) {
                continue;
            }
            const value = Number(data[key]);
            if (!Number.isInteger(value) || value < 0 || value > max) {
                return;
            }
            body.set(key, String(value));
        }

        fetch(saveUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
            body: body.toString(),
        })
            .then((response) => response.json().then((payload) => {
                this.show(response.ok && payload.saved ? 'Sonuç kaydedildi.' : 'Sonuç kaydedilemedi.');
            }))
            .catch(() => this.show('Sonuç kaydedilemedi.'));
    }
}
