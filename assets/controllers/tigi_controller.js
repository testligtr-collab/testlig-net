import { Controller } from '@hotwired/stimulus';

const PII = /\b\d{11}\b|\b0?5\d{2}[\s-]?\d{3}[\s-]?\d{2}[\s-]?\d{2}\b|şifrem\s*[:=]|parolam\s*[:=]/iu;
const OFF = /(\d\s*[x×+\-*/÷=]\s*\d)|(?<!\p{L})çöz(?!\p{L})|(?<!\p{L})cevabı\s+ne(?!\p{L})|(?<!\p{L})hesapla(?!\p{L})|ödevimi\s+(yap|çöz)/iu;
const STORE = 'tigi.help.groupHidden';

export default class extends Controller {
    static targets = ['fab', 'win', 'body', 'form', 'input', 'dock', 'hide', 'tab', 'wa'];

    connect() {
        const source = document.getElementById('tigi-kb');
        this.kb = source ? JSON.parse(source.content ? source.content.textContent : source.textContent) : null;
        this.opened = false;
        this.asked = 0;
        this.onKey = (event) => {
            if (event.key === 'Escape' && this.hasWinTarget && !this.winTarget.hidden) {
                this.close();
            }
        };
        this.onScroll = () => this.markScroll();
        // Panel sidebar "Tigi'ye sor" link: opens the widget when it is on the page; otherwise the link
        // simply goes to Destek.
        this.onOpenLink = (event) => {
            const link = event.target instanceof Element ? event.target.closest('[data-tigi-open]') : null;
            if (link && this.hasWinTarget) {
                event.preventDefault();
                if (this.winTarget.hidden) {
                    this.open();
                }
            }
        };
        document.addEventListener('click', this.onOpenLink);
        document.addEventListener('keydown', this.onKey);
        window.addEventListener('scroll', this.onScroll, { passive: true });
        if (this.hasWinTarget) {
            this.winTarget.hidden = true;
        }
        this.applyDock();
    }

    disconnect() {
        document.removeEventListener('click', this.onOpenLink);
        document.removeEventListener('keydown', this.onKey);
        window.removeEventListener('scroll', this.onScroll);
        window.clearTimeout(this.scrollTimer);
    }

    toggle() {
        if (!this.hasWinTarget) {
            return;
        }
        if (this.winTarget.hidden) {
            this.open();
        } else {
            this.close();
        }
    }

    open() {
        this.winTarget.hidden = false;
        this.fabTarget.setAttribute('aria-expanded', 'true');
        if (!this.opened && this.kb) {
            this.opened = true;
            this.add(this.kb.karsilama, 'bot');
            this.chips(this.kb.cipler);
            if (this.kb.whatsapp && this.whatsappVisible()) {
                this.buttons([{ etiket: 'WhatsApp’tan yaz', href: this.kb.whatsapp }]);
            }
        }
        window.setTimeout(() => this.inputTarget.focus(), 50);
    }

    close() {
        this.winTarget.hidden = true;
        this.fabTarget.setAttribute('aria-expanded', 'false');
        this.fabTarget.focus();
    }

    hideDock() {
        if (!this.kb?.gizlenebilir) {
            return;
        }
        this.writeHidden(true);
        if (this.hasWinTarget && !this.winTarget.hidden) {
            this.close();
        }
        this.applyDock();
        if (this.hasTabTarget) {
            this.tabTarget.focus();
        }
    }

    showDock() {
        this.writeHidden(false);
        this.applyDock();
        if (this.hasFabTarget && !this.fabTarget.hidden) {
            this.fabTarget.focus();
        } else if (this.hasWaTarget) {
            this.waTarget.focus();
        }
    }

    submit(event) {
        event.preventDefault();
        const value = this.inputTarget.value;
        this.inputTarget.value = '';
        this.ask(value);
    }

    ask(raw) {
        const question = String(raw).trim().slice(0, 200);
        if (!question || !this.kb) {
            return;
        }
        if (this.asked >= 40) {
            this.add('Bugünlük çok soru sordun. Devamı için destek sayfasını kullanabilirsin.', 'bot');
            return;
        }
        ++this.asked;
        this.add(question, 'me');
        const typing = document.createElement('div');
        typing.className = 'tg-typing';
        typing.textContent = 'Tigi yazıyor…';
        this.bodyTarget.appendChild(typing);
        this.bodyTarget.scrollTop = this.bodyTarget.scrollHeight;
        window.setTimeout(() => {
            typing.remove();
            const reply = this.reply(question);
            const node = this.add(reply.yanit, 'bot');
            this.buttons(reply.dugmeler, node);
            if (reply.bilinmeyen) {
                this.chips(this.kb.cipler.slice(0, 4));
                this.reportUnknown();
            }
        }, 450);
    }

    reply(question) {
        if (PII.test(question)) {
            return { yanit: this.kb.kisisel, dugmeler: this.supportButtons() };
        }
        if (OFF.test(this.normalize(question))) {
            const buttons = [];
            if (this.kb.kayit) {
                buttons.push({ etiket: 'Ücretsiz kayıt ol', href: this.kb.kayit });
            }
            return { yanit: this.kb.konu_disi, dugmeler: buttons };
        }
        const match = this.match(question);
        if (match) {
            return { yanit: match.yanit, dugmeler: match.dugmeler };
        }
        return { yanit: this.kb.bilinmeyen, dugmeler: this.supportButtons(), bilinmeyen: true };
    }

    match(question) {
        const normalized = this.normalize(question);
        let best = null;
        let bestScore = 0;
        for (const answer of this.kb.yanitlar) {
            let score = 0;
            for (const keyword of answer.anahtar) {
                const key = this.normalize(keyword);
                if (key && normalized.includes(key)) {
                    score += 2 + key.length / 6;
                }
            }
            const title = new Set(this.normalize(answer.soru).split(' ').filter((word) => word.length > 3));
            for (const word of normalized.split(' ')) {
                if (word.length > 3 && title.has(word)) {
                    score += 1;
                }
            }
            if (score < 2) {
                continue;
            }
            if (this.kb.rol && answer.section === this.kb.rol) {
                score += 1.5;
            }
            if (score > bestScore) {
                bestScore = score;
                best = answer;
            }
        }
        return best;
    }

    normalize(value) {
        return String(value)
            .replace(/I/g, 'ı')
            .replace(/İ/g, 'i')
            .toLocaleLowerCase('tr-TR')
            .replace(/[’'`´]/g, '')
            .replace(/[^\p{L}\p{N}_\s+\-=x×÷*/.]/gu, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    add(text, who) {
        const node = document.createElement('div');
        node.className = 'tg-m ' + (who === 'me' ? 'tg-me' : 'tg-bot');
        node.textContent = text;
        this.bodyTarget.appendChild(node);
        this.bodyTarget.scrollTop = this.bodyTarget.scrollHeight;
        return node;
    }

    chips(list) {
        if (!list || list.length === 0) {
            return;
        }
        const wrap = document.createElement('div');
        wrap.className = 'tg-chips';
        for (const label of list) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.addEventListener('click', () => this.ask(label));
            wrap.appendChild(button);
        }
        this.bodyTarget.appendChild(wrap);
        this.bodyTarget.scrollTop = this.bodyTarget.scrollHeight;
    }

    buttons(list, host) {
        if (!list || list.length === 0) {
            return;
        }
        const wrap = document.createElement('div');
        wrap.className = 'tg-btns';
        for (const item of list) {
            if (!item.href || item.href.startsWith('http') && !item.href.startsWith('https://wa.me/')) {
                continue;
            }
            const link = document.createElement('a');
            link.href = item.href;
            link.textContent = item.etiket;
            if (item.href.startsWith('https://wa.me/')) {
                link.rel = 'noopener noreferrer';
            }
            wrap.appendChild(link);
        }
        (host ?? this.bodyTarget).appendChild(wrap);
        this.bodyTarget.scrollTop = this.bodyTarget.scrollHeight;
    }

    supportButtons() {
        return this.kb.destek ? [{ etiket: 'Destek', href: this.kb.destek }] : [];
    }

    reportUnknown() {
        const body = new URLSearchParams();
        body.set('_token', this.kb.token);
        body.set('website', '');
        fetch(this.kb.olay, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body,
            credentials: 'same-origin',
        }).catch(() => {});
    }

    applyDock() {
        const tigiOn = this.tigiVisible();
        const waOn = this.whatsappVisible();
        const hidden = this.groupHidden();
        if (this.hasFabTarget) {
            this.fabTarget.hidden = !tigiOn || hidden;
        }
        if (this.hasWaTarget) {
            this.waTarget.hidden = !waOn || hidden;
        }
        if (this.hasHideTarget) {
            this.hideTarget.hidden = hidden || (!tigiOn && !waOn);
        }
        if (this.hasDockTarget) {
            this.dockTarget.hidden = hidden || (!tigiOn && !waOn);
        }
        if (this.hasTabTarget) {
            this.tabTarget.hidden = !this.kb?.gizlenebilir || !hidden || (!tigiOn && !waOn);
        }
        if (this.hasWinTarget && (!tigiOn || hidden)) {
            this.winTarget.hidden = true;
        }
    }

    tigiVisible() {
        if (this.kb?.hesap && this.kb.hesap.tigi === false) {
            return false;
        }
        return true;
    }

    whatsappVisible() {
        if (!this.kb?.whatsapp) {
            return false;
        }
        if (this.kb.hesap && this.kb.hesap.whatsapp === false) {
            return false;
        }
        return true;
    }

    groupHidden() {
        if (!this.kb?.gizlenebilir) {
            return false;
        }
        const stored = this.readHidden();
        if (stored === true || stored === false) {
            return stored;
        }
        return Boolean(this.kb.mobil_gizli) && window.matchMedia('(max-width: 640px)').matches;
    }

    readHidden() {
        try {
            const value = window.localStorage.getItem(STORE);
            if (value === '1') {
                return true;
            }
            if (value === '0') {
                return false;
            }
        } catch {
            return this.pageHidden === true;
        }
        return null;
    }

    writeHidden(hidden) {
        this.pageHidden = hidden;
        try {
            window.localStorage.setItem(STORE, hidden ? '1' : '0');
        } catch {
            // localStorage blocked: keep the choice for this page only.
        }
    }

    markScroll() {
        if (!this.hasDockTarget || window.innerWidth > 640) {
            return;
        }
        this.dockTarget.classList.add('tg-scroll');
        window.clearTimeout(this.scrollTimer);
        this.scrollTimer = window.setTimeout(() => this.dockTarget.classList.remove('tg-scroll'), 400);
    }
}
