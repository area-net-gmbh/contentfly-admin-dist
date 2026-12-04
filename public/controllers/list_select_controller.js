/*
 * The list's multi-selection (002-004-0004).
 *
 * THE CHECKBOXES ARE THE STATE, this controller only reads them. It keeps no list of its own, so
 * a box the browser restored after a back navigation, or one the reader ticked before the module
 * finished loading, is counted like any other — the same stance `admin/search` takes towards its
 * hidden input.
 *
 * WITHOUT THE MODULE THE SELECTION STILL WORKS. The row boxes are plain form fields and the
 * browser submits what is ticked; what is missing is the select-all box, which has no `name` and
 * therefore does nothing on its own, and the live count, which then keeps its initial wording.
 * Since 000-005-0002 two more things are missing: the bar's "Abbrechen" stays `hidden`, and a
 * submit without a chosen field is refused by the server instead of being caught in the panel —
 * which is why that refusal has a sentence of its own (`ListController::report()`). The
 * `<summary>` then keeps its own label and closes the panel, exactly as it did before.
 * Unlovely and working, as elsewhere in this package.
 *
 * THE BAR IS HIDDEN WITH THE `hidden` ATTRIBUTE, not with a class of the stylesheet — the same
 * decision the form's inactive tab panel follows: the attribute is what assistive technology
 * reads, and a stylesheet that fails to load must not leave an empty bar claiming a selection.
 */

import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['all', 'row', 'bar', 'count', 'change', 'open', 'cancel', 'warn'];

    connect() {
        this.onRow = () => this.update();
        this.onAll = () => this.toggleAll();
        this.onSubmit = (event) => {
            this.guardDelete(event);
            this.guardField(event);
        };
        this.onToggle = () => this.showPanelState();
        this.onCancel = () => this.closePanel();
        /*
         * `toggle` KOMMT ZU SPAET, UM DEN FOKUS ZU LESEN: Bis es feuert, steht
         * `document.activeElement` schon auf `<body>` — gemessen, nicht vermutet. Deshalb wird
         * hier vermerkt, dass das Oeffnen von einer Bedienung am `<summary>` ausging; nur dann
         * nimmt das Panel den Fokus mit. Ein Panel, das beim Laden offen ist, zieht ihn damit
         * nicht an sich.
         */
        this.onOpenIntent = () => { this.vomSummary = true; };

        this.rowTargets.forEach((row) => row.addEventListener('change', this.onRow));
        this.element.addEventListener('submit', this.onSubmit);

        if (this.hasChangeTarget) {
            this.changeTarget.addEventListener('toggle', this.onToggle);
            this.showPanelState();
        }

        if (this.hasCancelTarget) {
            this.cancelTarget.addEventListener('click', this.onCancel);
        }

        if (this.hasOpenTarget) {
            this.openTarget.addEventListener('click', this.onOpenIntent);
            this.openTarget.addEventListener('keydown', this.onOpenIntent);
        }

        if (this.hasAllTarget) {
            this.allTarget.addEventListener('change', this.onAll);
        }

        this.update();
    }

    disconnect() {
        this.rowTargets.forEach((row) => row.removeEventListener('change', this.onRow));
        this.element.removeEventListener('submit', this.onSubmit);

        if (this.hasChangeTarget) {
            this.changeTarget.removeEventListener('toggle', this.onToggle);
        }

        if (this.hasCancelTarget) {
            this.cancelTarget.removeEventListener('click', this.onCancel);
            this.cancelTarget.hidden = true;
        }

        /*
         * THE SUMMARY COMES BACK. Without this module it is the only way to close the panel, so
         * leaving it hidden after a disconnect would lock the panel open.
         */
        if (this.hasOpenTarget) {
            this.openTarget.removeEventListener('click', this.onOpenIntent);
            this.openTarget.removeEventListener('keydown', this.onOpenIntent);
            this.openTarget.hidden = false;
        }

        if (this.hasAllTarget) {
            this.allTarget.removeEventListener('change', this.onAll);
        }

        if (this.hasBarTarget) {
            this.barTarget.hidden = false;
        }
    }

    get checked() {
        return this.rowTargets.filter((row) => row.checked);
    }

    /*
     * A DELETE OVER A SELECTION IS ASKED BACK, and the browser's own dialog is what asks. There
     * is no undo behind it: the core deletes one record per call and nothing collects them again.
     * Without this module the dialog is missing and the delete goes through on the first press —
     * that is the honest consequence of the no-JavaScript fallback and not a hole to paper over
     * here, because a server-side confirmation step would be a second page in the way of every
     * single delete.
     *
     * `event.submitter` IS WHAT MAKES THIS PRECISE. The same form carries the change action, and
     * reading the pressed button is the only way to tell the two apart — a guard on the form as a
     * whole would ask the question before an ordinary field change as well.
     */
    guardDelete(event) {
        const pressed = event.submitter;

        if (pressed === null || pressed === undefined || pressed.value !== 'delete') {
            return;
        }

        const picked = this.checked.length;
        const what = picked === 1 ? 'Ein Datensatz wird' : `${picked} Datensätze werden`;

        if (!window.confirm(`${what} gelöscht. Das kann nicht zurückgenommen werden.`)) {
            event.preventDefault();
        }
    }

    /*
     * WHICH FIELD IS PICKED, or null. The radios are the state, exactly as the row boxes are —
     * this reads them and keeps no copy.
     */
    get pickedField() {
        const picked = this.element.querySelector('input[type="radio"][name="field"]:checked');

        return picked === null ? null : picked.value;
    }

    /*
     * ASKING FOR A FIELD BEFORE THE SUBMIT, not after the round trip. The server still refuses a
     * missing field — this is not the guard, it is the part the editor can act on: the panel
     * stays open, the selection survives and the sentence stands where they are looking. Before
     * 000-005-0002 the whole thing closed silently and the refusal appeared above the list,
     * while the bar sits at the bottom of the window.
     */
    guardField(event) {
        if (event.defaultPrevented || !this.hasChangeTarget) {
            return;
        }

        const pressed = event.submitter;

        if (pressed === null || pressed === undefined || pressed.value !== 'change') {
            return;
        }

        if (this.pickedField !== null) {
            this.hideWarning();

            return;
        }

        event.preventDefault();
        this.changeTarget.open = true;
        this.showPanelState();

        if (this.hasWarnTarget) {
            this.warnTarget.hidden = false;
        }
    }

    hideWarning() {
        if (this.hasWarnTarget) {
            this.warnTarget.hidden = true;
        }
    }

    /*
     * OPEN AND CLOSED LOOK DIFFERENT, and that is the whole point of the swap. Closed, the
     * `<summary>` is the way in and says so. Open, it used to repeat "Ein Feld ändern" as a
     * heading that read like a second trigger (the pilot said so); it steps aside and the
     * bar's "Abbrechen" takes over, where the other actions are.
     */
    showPanelState() {
        const open = this.changeTarget.open;

        /*
         * DER FOKUS WANDERT MIT. Wer das Panel mit der Tastatur oeffnet, steht auf dem
         * `<summary>` — es einfach zu verstecken wuerde den Fokus auf `<body>` werfen, und der
         * naechste Tab finge wieder oben auf der Seite an statt im Panel. Verschoben wird nur,
         * wenn das verschwindende Element den Fokus wirklich hat: Beim `connect()` laeuft diese
         * Methode auch, und dort darf sie niemandem den Fokus wegnehmen.
         */
        const kamVomSummary = this.vomSummary === true;
        this.vomSummary = false;

        if (this.hasOpenTarget) {
            this.openTarget.hidden = open;
        }

        if (this.hasCancelTarget) {
            /*
             * Beim Schliessen steht der Fokus noch auf „Abbrechen" — dieser Zweig laeuft
             * synchron aus dessen eigenem Klick, anders als der Oeffnen-Fall oben.
             */
            const gibtFokusZurueck = !open && this.hasOpenTarget && document.activeElement === this.cancelTarget;

            this.cancelTarget.hidden = !open;

            if (open && kamVomSummary) {
                this.cancelTarget.focus();
            } else if (gibtFokusZurueck) {
                this.openTarget.focus();
            }
        }

        if (!open) {
            this.hideWarning();
        }
    }

    /*
     * CANCEL DROPS THE FIELD, NOT THE SELECTION. The ticked rows are what the editor built up
     * before opening the panel; throwing them away here would punish a wrong turn.
     */
    closePanel() {
        this.element.querySelectorAll('input[type="radio"][name="field"]:checked')
            .forEach((radio) => { radio.checked = false; });

        this.changeTarget.open = false;
        this.showPanelState();
    }

    toggleAll() {
        this.rowTargets.forEach((row) => {
            row.checked = this.allTarget.checked;
        });

        this.update();
    }

    update() {
        const picked = this.checked.length;

        if (this.hasAllTarget) {
            this.allTarget.checked = picked > 0 && picked === this.rowTargets.length;

            /*
             * THE MIXED STATE IS NOT A THIRD VALUE THE BOX CAN BE SET TO. `indeterminate` only
             * changes how the box is drawn; `checked` stays whatever it was, which is why it is
             * written above before this line and not instead of it.
             */
            this.allTarget.indeterminate = picked > 0 && picked < this.rowTargets.length;
        }

        if (this.hasBarTarget) {
            this.barTarget.hidden = picked === 0;
        }

        if (this.hasCountTarget) {
            this.countTarget.textContent =
                picked === 1 ? '1 Zeile markiert' : `${picked} Zeilen markiert`;
        }
    }
}
