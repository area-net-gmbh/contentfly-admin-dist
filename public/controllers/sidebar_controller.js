/*
 * The sidebar, collapsible on a narrow device (016-002-0004).
 *
 * WHY THIS IS JAVASCRIPT AT ALL. A fixed sidebar takes half the screen of a phone, and the only
 * other way to fold it away without script is a `:target` link — which writes a fragment into
 * the address, breaks the back button and does not survive a Turbo page change. Opening and
 * closing a navigation is the one thing here that is genuinely client state.
 *
 * IT HIDES, IT DOES NOT REVEAL — the stance `tabs_controller.js` records. The CSS decides what
 * happens below the breakpoint; this controller only writes `data-sidebar` on the shell and
 * `aria-expanded` on the button. A module that fails to load therefore leaves a page whose
 * sidebar is folded away on a narrow screen and fully there on a wide one, which is the honest
 * degradation: nothing is announced that is not operable.
 *
 * THE STATE LIVES IN `sessionStorage`, NOT IN THE DOM. Turbo replaces the body on every page
 * change, so an open bar would fold itself on the first click — more annoying than a fixed one.
 * `data-turbo-permanent` on the bar was the alternative and is wrong here: the bar's own markup
 * changes from page to page, because it marks the entry being looked at. Session scope and not
 * `localStorage`, because this is the state of one visit, not a setting.
 *
 * EVERY ACCESS IS GUARDED. `sessionStorage` throws rather than returns null in a Safari private
 * window and wherever site data is blocked, and a navigation that cannot be opened because its
 * state could not be read would be the worst possible trade.
 */

import { Controller } from '@hotwired/stimulus';

const STORAGE_KEY = 'contentfly-admin.sidebar';

export default class extends Controller {
    static targets = ['toggle', 'menu'];

    connect() {
        /*
         * WIEDERHERSTELLEN SCHREIBT NICHT ZURUECK. Es ist kein Zustandswechsel, und ein
         * Schreibzugriff bei jedem Seitenaufbau waere einer ohne Anlass.
         */
        this.apply(this.stored(), false);

        /*
         * ESC ONLY WHERE THERE IS SOMETHING TO CLOSE. Above the breakpoint the button is
         * `display: none`, so `offsetParent` is null — and a keypress that silently flipped the
         * stored state on a desktop would surprise whoever resizes the window afterwards.
         */
        this.escape = (event) => {
            if (event.key === 'Escape' && this.isOpen() && this.toggleTarget.offsetParent !== null) {
                this.close(true);
            }
        };

        document.addEventListener('keydown', this.escape);
    }

    disconnect() {
        document.removeEventListener('keydown', this.escape);
    }

    toggle() {
        if (this.isOpen()) {
            this.close(true);
        } else {
            this.open();
        }
    }

    /*
     * FOCUS MOVES INTO THE BAR ON OPENING, and that is what makes it operable by keyboard: the
     * bar stands *before* the button in the document, so Tab out of the button would walk into
     * the page content instead. Esc puts the focus back on the button. No focus trap — this is
     * a disclosure, not a dialog, and a hand-written trap is what ADR 0023 avoids.
     */
    open() {
        this.apply(true);

        /*
         * `.admin-nav__link` UND NICHT `a`: mit gesetztem `brand.logo` steht der Markenlink zur
         * Startseite vor den Eintraegen, und der Fokus gehoert auf den ersten Eintrag.
         */
        const first = this.hasMenuTarget ? this.menuTarget.querySelector('.admin-nav__link') : null;

        if (first !== null) {
            first.focus();
        }
    }

    close(focusToggle) {
        this.apply(false);

        if (focusToggle) {
            this.toggleTarget.focus();
        }
    }

    isOpen() {
        return this.element.dataset.sidebar === 'open';
    }

    apply(open, persist = true) {
        this.element.dataset.sidebar = open ? 'open' : 'closed';
        this.toggleTarget.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (!persist) {
            return;
        }

        try {
            window.sessionStorage.setItem(STORAGE_KEY, open ? 'open' : 'closed');
        } catch (error) {
            /* No store, no memory — the bar still opens and closes for this page. */
        }
    }

    stored() {
        try {
            return window.sessionStorage.getItem(STORAGE_KEY) === 'open';
        } catch (error) {
            return false;
        }
    }
}
