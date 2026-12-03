/*
 * The form's field groups, switched without leaving the page (002-006-0003).
 *
 * WHY THIS IS JAVASCRIPT AT ALL. Everything else the admin does navigates: sorting and paging
 * in the list are plain links, because their state belongs in the URL and a round trip costs
 * nothing. A tab is the opposite case — the form around it holds input nobody has saved yet,
 * and a server round trip to change tabs would discard it.
 *
 * IT HIDES, IT DOES NOT REVEAL. Every panel is visible in the delivered HTML and this controller
 * hides the inactive ones when it connects. The other way round — panels hidden in CSS, revealed
 * by script — would turn a module that fails to load into a form showing one group of fields
 * and no sign that the rest exist.
 *
 * A GROUP WITH A FINDING OPENS FIRST (002-006-0005). A validation error belonging to a field in
 * a hidden group would otherwise be announced about something the editor cannot see. The server
 * marks that panel with `data-admin-tabs-invalid`; which group it is can only be known there,
 * because the core reports the finding to the request, not to the page.
 *
 * AND IT CATCHES THE SUBMIT THAT THE BROWSER REFUSES (000-002-0006). A `required` control in a
 * hidden panel cannot be focused, so the browser declines the submit, logs `An invalid form
 * control ... is not focusable` to a console nobody has open, and shows the editor **nothing**.
 * The page does not move, no message appears, and the save looks as if it had simply done
 * nothing. That is the worst shape a failure can take: the editor walks away believing the
 * record is saved.
 *
 * THE NATIVE BUBBLE IS NOT THE ANSWER HERE, because it is exactly what cannot be shown — it
 * points at an element that is not on screen. So this controller takes the `invalid` event, says
 * at the head of the form which field is missing and in which group, and marks that group in the
 * bar. **It deliberately does not switch groups**: the editor is in the middle of something, and
 * a form that jumps away under their hands takes the place they were working at with it.
 */

import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['tab', 'panel'];

    connect() {
        const invalid = this.panelTargets.findIndex(
            (panel) => panel.dataset.adminTabsInvalid === 'true',
        );

        this.activate(invalid === -1 ? 0 : invalid);

        this.form = this.element.closest('form');

        if (this.form === null) {
            return;
        }

        /*
         * CAPTURE, WEIL `invalid` NICHT AUFSTEIGT. Es wird am Bedienelement selbst ausgeloest und
         * geht nicht an das Formular weiter; nur in der Abstiegsphase ist es von hier aus zu
         * sehen.
         */
        this.onInvalid = (event) => this.markInvalid(event.target);
        this.onSubmit = () => this.clearInvalid();

        this.form.addEventListener('invalid', this.onInvalid, true);
        this.form.addEventListener('submit', this.onSubmit, true);
    }

    disconnect() {
        if (this.form === undefined || this.form === null) {
            return;
        }

        this.form.removeEventListener('invalid', this.onInvalid, true);
        this.form.removeEventListener('submit', this.onSubmit, true);
        this.notice?.remove();
    }

    /*
     * Jeder neue Versuch faengt sauber an — sonst stehen die Markierungen eines behobenen
     * Fehlers weiter da und behaupten ein Problem, das es nicht mehr gibt.
     */
    clearInvalid() {
        this.fehlend = [];
        this.notice?.remove();
        this.notice = undefined;

        this.tabTargets.forEach((tab) => tab.classList.remove('admin-form__tab--invalid'));
    }

    markInvalid(control) {
        const panel = control.closest('.admin-form__panel');
        const index = panel === null ? -1 : this.panelTargets.indexOf(panel);
        const label = this.element.querySelector(`label[for="${control.id}"]`);
        const name = label === null ? control.name : label.textContent.replace('*', '').trim();

        if (this.fehlend === undefined) {
            this.fehlend = [];
        }

        if (index !== -1) {
            this.tabTargets[index].classList.add('admin-form__tab--invalid');
        }

        const gruppe = index === -1 ? null : this.tabTargets[index].textContent.trim();

        this.fehlend.push(gruppe === null ? `„${name}"` : `„${name}" im Reiter „${gruppe}"`);
        this.showNotice();
    }

    /*
     * EINE MELDUNG, NICHT EINE JE FELD. `invalid` kommt pro Bedienelement; vier leere
     * Pflichtfelder waeren sonst vier Kaesten uebereinander.
     */
    showNotice() {
        if (this.notice === undefined) {
            this.notice = document.createElement('p');
            this.notice.className = 'admin-form__error';
            this.notice.setAttribute('role', 'alert');
            this.element.parentNode.insertBefore(this.notice, this.element);
        }

        this.notice.textContent = this.fehlend.length === 1
            ? `Es fehlt noch eine Angabe: ${this.fehlend[0]}. Gespeichert wurde nichts.`
            : `Es fehlen noch Angaben: ${this.fehlend.join(', ')}. Gespeichert wurde nichts.`;
    }

    select(event) {
        this.activate(this.tabTargets.indexOf(event.currentTarget));
    }

    /*
     * The arrow keys of the ARIA tabs pattern, and only those: Home and End earn their keep on a
     * bar with many tabs, and a form's field groups are counted on one hand.
     */
    key(event) {
        const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];

        if (step === undefined) {
            return;
        }

        event.preventDefault();

        const count = this.tabTargets.length;
        const next = (this.tabTargets.indexOf(event.currentTarget) + step + count) % count;

        this.activate(next);
        this.tabTargets[next].focus();
    }

    /*
     * `tabindex` moves with the selection on purpose. A tab bar is one stop in the tab order,
     * not one per tab — Tab enters it and leaves it, the arrow keys move inside it.
     */
    activate(active) {
        this.tabTargets.forEach((tab, index) => {
            const on = index === active;

            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.setAttribute('tabindex', on ? '0' : '-1');
        });

        this.panelTargets.forEach((panel, index) => {
            panel.hidden = index !== active;
        });
    }
}
