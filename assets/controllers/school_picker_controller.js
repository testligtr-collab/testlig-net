import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['province', 'district', 'type', 'query', 'school', 'selected', 'results', 'empty', 'more', 'mode', 'suggestion'];

    static values = {
        placesUrl: String,
        searchUrl: String,
        province: String,
        district: String,
        school: String,
        schoolName: String,
    };

    connect() {
        this.page = 1;
        this.requestId = 0;
        this.loadDistricts();
        if (this.schoolValue && this.schoolNameValue) {
            this.showSelected(this.schoolNameValue);
        }
        if (this.hasQueryTarget && new URLSearchParams(window.location.search).has('school_lookup')) {
            this.search(false);
        }
    }

    provinceChanged() {
        this.districtValue = '';
        this.clearSchool();
        this.loadDistricts();
        this.closeResults();
    }

    districtChanged() {
        this.districtValue = this.districtTarget.value;
        this.clearSchool();
        this.search(false);
        this.open();
    }

    filterChanged() {
        this.search(false);
        this.open();
    }

    queryChanged() {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => {
            this.search(false);
            this.open();
        }, 250);
    }

    open() {
        if (this.modeTarget.value === 'suggestion') {
            return;
        }
        this.resultsTarget.hidden = false;
        if (!this.resultsTarget.querySelector('[data-school-id]') && !this.loading) {
            this.search(false);
        }
    }

    more() {
        this.page += 1;
        this.search(true);
    }

    choose(event) {
        const option = event.currentTarget;
        this.schoolTarget.value = option.dataset.schoolId || '';
        this.modeTarget.value = 'list';
        this.showSelected(option.dataset.schoolName || '');
        this.queryTarget.value = option.dataset.schoolName || '';
        this.resultsTarget.querySelectorAll('[data-school-id]').forEach((item) => {
            item.setAttribute('aria-selected', item === option ? 'true' : 'false');
        });
        this.closeResults();
        this.suggestionTarget.hidden = true;
    }

    suggest() {
        this.modeTarget.value = 'suggestion';
        this.schoolTarget.value = '';
        this.showSelected('');
        this.closeResults();
        this.suggestionTarget.hidden = false;
        const name = this.suggestionTarget.querySelector('input[name="suggestion_name"]');
        if (name) {
            if (!name.value && this.queryTarget.value) {
                name.value = this.queryTarget.value;
            }
            name.focus();
        }
    }

    useList() {
        this.modeTarget.value = 'list';
        this.suggestionTarget.hidden = true;
        this.open();
    }

    async loadDistricts() {
        const provinceId = this.provinceTarget.value;
        const selected = this.districtValue;
        this.districtTarget.replaceChildren(this.option('', 'İlçe seçin'));
        if (!provinceId) {
            return;
        }
        const url = new URL(this.placesUrlValue, window.location.origin);
        url.searchParams.set('parent', provinceId);
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok || this.provinceTarget.value !== provinceId) {
                return;
            }
            const payload = await response.json();
            (payload.locations || []).forEach((row) => {
                const option = this.option(row.id, row.name);
                option.selected = row.id === selected;
                this.districtTarget.appendChild(option);
            });
        } catch {
            // The district list stays empty; the user can retry by choosing the province again.
        }
    }

    async search(append) {
        if (!append) {
            this.page = 1;
        }
        const id = ++this.requestId;
        this.loading = true;
        const url = new URL(this.searchUrlValue, window.location.origin);
        if (this.districtTarget.value) {
            url.searchParams.set('district', this.districtTarget.value);
        } else if (this.provinceTarget.value) {
            url.searchParams.set('province', this.provinceTarget.value);
        }
        if (this.typeTarget.value) {
            url.searchParams.set('type', this.typeTarget.value);
        }
        if (this.queryTarget.value.trim()) {
            url.searchParams.set('q', this.queryTarget.value.trim());
        }
        url.searchParams.set('page', String(this.page));
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (id !== this.requestId) {
                return;
            }
            const payload = response.ok ? await response.json() : { schools: [], hasMore: false };
            this.render(Array.isArray(payload.schools) ? payload.schools : [], Boolean(payload.hasMore), append);
        } catch {
            if (id === this.requestId) {
                this.render([], false, append);
            }
        } finally {
            if (id === this.requestId) {
                this.loading = false;
            }
        }
    }

    render(schools, hasMore, append) {
        const missing = this.resultsTarget.querySelector('.school-picker__missing');
        if (!append) {
            this.resultsTarget.querySelectorAll('[data-school-id], .school-picker__empty').forEach((item) => item.remove());
        }
        if (this.hasMoreTarget) {
            this.moreTarget.remove();
        }
        schools.forEach((row) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'school-picker__option';
            button.setAttribute('role', 'option');
            button.dataset.schoolId = row.id;
            button.dataset.schoolName = row.name;
            button.dataset.action = 'school-picker#choose';
            button.setAttribute('aria-selected', row.id === this.schoolTarget.value ? 'true' : 'false');
            const name = document.createElement('span');
            name.textContent = row.name;
            button.appendChild(name);
            if (row.typeLabel) {
                const badge = document.createElement('span');
                badge.className = `school-picker__badge school-picker__badge--${row.type}`;
                badge.textContent = row.typeLabel;
                button.appendChild(badge);
            }
            this.resultsTarget.insertBefore(button, missing);
        });
        if (!append && schools.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'school-picker__empty';
            empty.textContent = 'Okul bulunamadı.';
            this.resultsTarget.insertBefore(empty, missing);
        }
        if (hasMore) {
            const more = document.createElement('button');
            more.type = 'button';
            more.className = 'school-picker__more';
            more.dataset.schoolPickerTarget = 'more';
            more.dataset.action = 'school-picker#more';
            more.textContent = 'Daha fazla göster';
            this.resultsTarget.insertBefore(more, missing);
        }
    }

    clearSchool() {
        this.schoolTarget.value = '';
        this.showSelected('');
    }

    showSelected(name) {
        if (!this.hasSelectedTarget) {
            return;
        }
        this.selectedTarget.replaceChildren();
        if (name) {
            this.selectedTarget.append('Seçilen okul: ');
            const strong = document.createElement('strong');
            strong.textContent = name;
            this.selectedTarget.appendChild(strong);
            this.selectedTarget.hidden = false;
        } else {
            this.selectedTarget.hidden = true;
        }
    }

    closeResults() {
        this.resultsTarget.hidden = true;
    }

    option(value, label) {
        const option = document.createElement('option');
        option.value = value;
        option.textContent = label;
        return option;
    }
}
