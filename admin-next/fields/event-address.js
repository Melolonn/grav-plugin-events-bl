/**
 * Champ « Adresse » d'un événement : se remplit quand un lieu connu est choisi.
 *
 * Il surveille le champ Lieu (event-place.js) avec `watch` et `formChanged()`,
 * prévus par l'admin pour ça. L'adresse reste modifiable à la main.
 */

const TAG = window.__GRAV_FIELD_TAG;

const INPUT_CLASS = 'flex h-10 w-full rounded-lg border border-input bg-muted/50 px-3 py-2 text-sm transition-colors placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring';

class EventAddress extends HTMLElement {
    constructor() {
        super();
        this._value = '';
        this.watch = ['header.event.location'];
    }

    set value(value) {
        this._value = value == null ? '' : String(value);
        if (this._input && this._input.value !== this._value) {
            this._input.value = this._value;
        }
    }
    get value() { return this._value; }

    connectedCallback() {
        this.innerHTML = `<input type="text" class="${INPUT_CLASS}">`;
        this._input = this.querySelector('input');
        this._input.value = this._value;
        this._input.placeholder = (this.field && this.field.placeholder) || '';
        this._input.setAttribute('aria-label', (this.field && this.field.label) || 'Adresse');
        this._input.addEventListener('input', () => this._emit(this._input.value));
    }

    /** Appelé par l'admin quand le champ Lieu change */
    formChanged() {
        const places = (this.field && this.field.options) || [];
        const name = this.getValue('header.event.location');
        const place = places.find((p) => p.value === name);
        const address = place ? place.label : '';

        // Une adresse tapée à la main n'est jamais effacée, seulement celle d'un autre lieu connu
        const known = places.some((p) => p.label && p.label === this._value);
        if (address !== this._value && (address || known)) {
            this._input.value = address;
            this._emit(address);
        }
    }

    _emit(value) {
        this._value = value;
        this.dispatchEvent(new CustomEvent('change', { detail: value }));
    }
}

customElements.define(TAG, EventAddress);
