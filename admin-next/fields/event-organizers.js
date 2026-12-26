/**
 * Champ « Organisateur·ices » d'un événement : une ligne par collectif, avec son nom et son lien.
 *
 * Le nom est un champ event-place.js, donc avec le même menu que les lieux.
 * Les collectifs viennent de EventsPlugin::organizers(), dans `field.options` :
 * `value` = nom, `label` = lien. Choisir un collectif connu remplit son lien.
 *
 * Valeur enregistrée : { nom: lien }, dans l'ordre des lignes.
 */

const TAG = window.__GRAV_FIELD_TAG;
const NAME_TAG = TAG.replace('event-organizers', 'event-place');

const INPUT_CLASS = 'flex h-10 w-full rounded-lg border border-input bg-muted/50 px-3 py-2 text-sm transition-colors placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring';

class EventOrganizers extends HTMLElement {
    constructor() {
        super();
        this._rows = []; // [{ name, link }]
        this._saved = '{}';
    }

    set value(value) {
        const saved = JSON.stringify(value || {});
        if (saved === this._saved) return; // c'est la valeur que ce champ vient d'envoyer
        this._saved = saved;
        this._rows = Object.entries(value || {}).map(([name, link]) => ({ name, link: link == null ? '' : String(link) }));
        this._render();
    }
    get value() { return JSON.parse(this._saved); }

    get _known() { return (this.field && this.field.options) || []; }

    async connectedCallback() {
        this.innerHTML = `
            <style>
                .event-organizer { display: grid; grid-template-columns: 1fr 1fr 24px 32px; gap: 8px; align-items: start; margin-bottom: 8px; }
                .event-organizer > * { min-width: 0; }
                .event-organizer button { width: 100%; height: 40px; border-radius: 6px; font-size: 18px; opacity: .6; }
                .event-organizer div button { display: block; height: 20px; font-size: 13px; line-height: 20px; }
                .event-organizer button:hover, .event-organizer button:focus-visible { opacity: 1; background: var(--accent); }
                .event-organizer button:disabled { visibility: hidden; }
                @media (max-width: 640px) { /* téléphone : le lien passe sous le nom */
                    .event-organizer { grid-template-columns: 1fr 32px 32px; }
                    .event-organizer > input { grid-area: 2 / 1; }
                }
                .event-organizers-add { width: 100%; height: 36px; border: 1px dashed var(--border); border-radius: 8px; font-size: 14px; }
                .event-organizers-add:hover { border-color: var(--primary); }
            </style>
            <div class="event-organizers-rows"></div>
            <button type="button" class="event-organizers-add">+ Ajouter un collectif</button>
        `;
        this._list = this.querySelector('.event-organizers-rows');
        this.querySelector('.event-organizers-add').addEventListener('click', () => {
            this._rows.push({ name: '', link: '' });
            this._render();
            this._list.lastElementChild.querySelector('input').focus(); // ouvre le menu
        });
        // le champ Lieu est dans le même formulaire, mais il peut être chargé après celui-ci
        await customElements.whenDefined(NAME_TAG);
        this._ready = true;
        this._render();
    }

    _render() {
        if (!this._ready) return;
        this._list.replaceChildren(...this._rows.map((row, index) => this._row(row, index)));
    }

    _row(row, index) {
        const name = document.createElement(NAME_TAG);
        name.field = {
            options: this._known,
            label: 'Nom du collectif',
            placeholder: 'Choisir un collectif, ou taper un nom',
            hint: 'Nouveau collectif : il sera dans ce menu la prochaine fois.',
        };
        name.value = row.name;

        const link = document.createElement('input');
        link.type = 'text';
        link.className = INPUT_CLASS;
        link.placeholder = 'Lien (facultatif)';
        link.setAttribute('aria-label', 'Lien du collectif');
        link.value = row.link;

        name.addEventListener('change', (e) => {
            if (e.target !== name) return; // l'événement du champ texte lui-même
            row.name = name.value;
            const chosen = this._known.find((item) => item.value === row.name);
            const chosenLink = chosen ? chosen.label : '';
            // Un lien tapé à la main n'est jamais effacé, seulement celui d'un autre collectif connu
            if (chosenLink || this._known.some((item) => item.label && item.label === row.link)) {
                row.link = chosenLink;
                link.value = chosenLink;
            }
            this._emit();
        });
        link.addEventListener('input', () => { row.link = link.value; this._emit(); });

        const arrows = document.createElement('div');
        arrows.append(
            this._button('↑', 'Monter', index === 0, () => this._move(index, index - 1)),
            this._button('↓', 'Descendre', index === this._rows.length - 1, () => this._move(index, index + 1)),
        );

        const element = document.createElement('div');
        element.className = 'event-organizer';
        element.append(name, link, arrows, this._button('×', 'Enlever', false, () => this._rows.splice(index, 1)));
        return element;
    }

    _move(from, to) {
        this._rows.splice(to, 0, ...this._rows.splice(from, 1));
    }

    _button(text, label, disabled, onClick) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = text;
        button.title = label;
        button.setAttribute('aria-label', label);
        button.disabled = disabled;
        button.addEventListener('click', () => {
            onClick();
            this._render();
            this._emit();
        });
        return button;
    }

    _emit() {
        const value = {};
        this._rows.forEach(({ name, link }) => { if (name.trim()) value[name.trim()] = link.trim(); });
        this._saved = JSON.stringify(value);
        this.dispatchEvent(new CustomEvent('change', { detail: value }));
    }
}

customElements.define(TAG, EventOrganizers);
