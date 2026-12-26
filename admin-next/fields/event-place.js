/**
 * Champ « Lieu » d'un événement : texte libre, avec un menu des lieux déjà utilisés.
 *
 * Les lieux viennent de EventsPlugin::places(), dans `field.options` :
 * `value` = nom du lieu, `label` = son adresse.
 * L'adresse est remplie par l'autre champ, event-address.js.
 *
 * event-organizers.js s'en sert aussi, pour le nom des collectifs.
 */

const TAG = window.__GRAV_FIELD_TAG;

const INPUT_CLASS = 'flex h-10 w-full rounded-lg border border-input bg-muted/50 px-3 py-2 text-sm transition-colors placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring';

// pour chercher sans tenir compte des majuscules, des accents et du type d'apostrophe
const simplify = (text) => String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/’/g, "'").toLowerCase().trim();

class EventPlace extends HTMLElement {
    constructor() {
        super();
        this._value = '';
        this._active = -1; // lieu choisi avec les flèches du clavier
        this._shown = [];  // lieux affichés dans le menu
    }

    set value(value) {
        this._value = value == null ? '' : String(value);
        if (this._input && this._input.value !== this._value) {
            this._input.value = this._value;
        }
        if (this._hint) this._updateHint();
    }
    get value() { return this._value; }

    get _places() { return (this.field && this.field.options) || []; }

    connectedCallback() {
        this.innerHTML = `
            <style>
                .event-place { position: relative; }
                .event-place::after {
                    content: ''; position: absolute; top: 14px; right: 14px; width: 7px; height: 7px; opacity: .6;
                    border: solid currentColor; border-width: 0 1.5px 1.5px 0; transform: rotate(45deg); pointer-events: none;
                }
                .event-place input { padding-right: 32px; }
                .event-place-menu {
                    position: absolute; z-index: 50; top: 100%; left: 0; right: 0; margin-top: 4px; padding: 4px;
                    max-height: 16rem; overflow-y: auto; border: 1px solid var(--border); border-radius: 8px;
                    background: var(--popover); color: var(--popover-foreground); box-shadow: 0 8px 24px rgb(0 0 0 / .2);
                }
                .event-place-menu[hidden] { display: none; }
                .event-place-menu [role=option] { padding: 6px 12px; border-radius: 6px; font-size: 14px; cursor: pointer; }
                .event-place-menu [role=option]:hover,
                .event-place-menu [aria-selected=true] { background: var(--accent); color: var(--accent-foreground); }
                .event-place-menu small { display: block; font-size: 12px; opacity: .7; }
            </style>
            <div class="event-place">
                <input type="text" autocomplete="off" role="combobox" aria-expanded="false" class="${INPUT_CLASS}">
                <div class="event-place-menu" role="listbox" hidden></div>
            </div>
            <p class="text-xs text-muted-foreground" style="margin-top: 6px" hidden></p>
        `;
        this._input = this.querySelector('input');
        this._menu = this.querySelector('.event-place-menu');
        this._hint = this.querySelector('p');

        this._hint.textContent = (this.field && this.field.hint) || "Nouveau lieu : remplissez aussi l'adresse. Il sera dans ce menu la prochaine fois.";
        this._input.value = this._value;
        this._input.placeholder = (this.field && this.field.placeholder) || '';
        this._input.setAttribute('aria-label', (this.field && this.field.label) || 'Lieu');

        this._input.addEventListener('focus', () => this._open(true));
        this._input.addEventListener('click', () => { if (this._menu.hidden) this._open(true); });
        this._input.addEventListener('input', () => { this._emit(this._input.value); this._open(false); });
        this._input.addEventListener('keydown', (e) => this._onKey(e));
        this._input.addEventListener('blur', () => { this._close(); this._updateHint(); });
        // mousedown et pas click : le champ garde le curseur, donc le menu ne se ferme pas avant
        this._menu.addEventListener('mousedown', (e) => {
            e.preventDefault();
            const option = e.target.closest('[role=option]');
            if (option) this._choose(this._shown[Number(option.dataset.index)]);
        });
        this._updateHint();
    }

    /** Ouvre le menu, avec tous les lieux ou seulement ceux qui contiennent le texte tapé */
    _open(all) {
        const typed = simplify(this._input.value);
        this._shown = this._places.filter((place) => all || simplify(`${place.value} ${place.label}`).includes(typed));
        this._active = -1;
        this._menu.replaceChildren(...this._shown.map((place, index) => {
            const option = document.createElement('div');
            option.setAttribute('role', 'option');
            option.dataset.index = index;
            option.textContent = place.value;
            if (place.label) {
                const address = document.createElement('small');
                address.textContent = place.label;
                option.append(address);
            }
            return option;
        }));
        this._toggle(this._shown.length > 0);
        // le lieu est en bas du formulaire : fait défiler la page pour voir le menu en entier
        this._menu.scrollIntoView({ block: 'nearest' });
    }

    _close() { this._toggle(false); }

    _toggle(open) {
        this._menu.hidden = !open;
        this._input.setAttribute('aria-expanded', String(open));
    }

    _choose(place) {
        this._input.value = place.value;
        this._emit(place.value);
        this._close();
        this._updateHint();
    }

    _onKey(e) {
        if (e.key === 'Escape') {
            this._close();
        } else if (e.key === 'Enter' && !this._menu.hidden && this._active >= 0) {
            e.preventDefault();
            this._choose(this._shown[this._active]);
        } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (this._menu.hidden) this._open(true);
            const last = this._shown.length - 1;
            this._active = e.key === 'ArrowDown' ? Math.min(this._active + 1, last) : Math.max(this._active - 1, 0);
            [...this._menu.children].forEach((option, index) => {
                option.setAttribute('aria-selected', String(index === this._active));
                if (index === this._active) option.scrollIntoView({ block: 'nearest' });
            });
        }
    }

    _updateHint() {
        const name = simplify(this._value);
        const known = this._places.some((place) => simplify(place.value) === name);
        this._hint.hidden = !name || known || document.activeElement === this._input;
    }

    _emit(value) {
        this._value = value;
        this.dispatchEvent(new CustomEvent('change', { detail: value }));
    }
}

customElements.define(TAG, EventPlace);
