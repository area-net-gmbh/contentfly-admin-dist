/*
 * Formatted text in a form field (002-007-0005).
 *
 * THE TEXTAREA STAYS THE FIELD. This controller does not replace it, it puts an editable surface
 * in front of it and keeps the two in step; the textarea is what the browser submits. The same
 * stance as `admin/tabs`: a module that fails to load leaves a plain textarea holding HTML —
 * unlovely and completely usable — instead of a field that can no longer be edited at all.
 *
 * NOTHING HERE IS A SECURITY MEASURE. Whatever this produces is reduced on the server by
 * `View\RichText` to the elements the toolbar offers. That is not redundancy: a filter in the
 * browser is bypassed by posting the form by hand, which costs one line of `curl`. The toolbar
 * and the server's allowlist are meant to be read together, and the server one is the promise.
 *
 * `document.execCommand` IS DEPRECATED AND IS STILL THE RIGHT CHOICE. It is the only way to apply
 * formatting to a selection without a third-party library, and the package ships no npm build
 * (ADR 0007). Every current browser implements it; when one stops, this field degrades to its
 * textarea rather than breaking, which is the whole reason the textarea stays underneath.
 */

import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['source', 'bar'];

    static values = { field: String, rules: String };

    connect() {
    /*
     * WAS EIN FRUEHERER LAUF ANGELEGT HAT, WIRD ZUERST WEGGERAEUMT (000-002-0005).
     *
     * Turbo nimmt seinen Schnappschuss der Seite, **bevor** `disconnect()` laeuft — in den
     * zwischengespeicherten Stand wandern die hier erzeugten Elemente also mit hinein. Wird er
     * danach wieder eingesetzt, etwa beim Neu-Rendern nach einer abgelehnten Speicherung,
     * verbindet dieser Controller an einem Element, das sie schon traegt, und legt ein zweites
     * Mal an: zwei Knoepfe, zwei Flaechen, zwei Beschriftungen. Am Pilot gibbs.de genau so
     * gesehen.
     *
     * AUFGERAEUMT STATT UEBERNOMMEN, weil der Zustand ohnehin woanders steht: Das versteckte
     * Feld ist die Quelle, und der neu aufgebaute Stand ist damit derselbe. Das Vorhandene zu
     * uebernehmen waere der laengere Weg zum selben Ergebnis.
     */
        for (const uebrig of this.element.querySelectorAll('.admin-form__rte-surface')) {
            uebrig.remove();
        }

        this.surface = document.createElement('div');
        this.surface.className = 'admin-form__rte-surface';
        this.surface.contentEditable = 'true';
        this.surface.innerHTML = this.sourceTarget.value;

        /*
         * THE LABEL KEEPS POINTING AT THE TEXTAREA, which is now hidden, so the surface carries
         * the accessible name itself. Without this the editable area is an unnamed text box to a
         * screen reader — the field's label would be announced for something invisible.
         */
        this.surface.setAttribute('role', 'textbox');
        this.surface.setAttribute('aria-multiline', 'true');

        const label = document.querySelector(`label[for="${this.fieldValue}"]`);

        if (label !== null) {
            this.surface.setAttribute('aria-label', label.textContent.trim());
        }

        if (this.sourceTarget.getAttribute('aria-describedby') !== null) {
            this.surface.setAttribute('aria-describedby', this.sourceTarget.getAttribute('aria-describedby'));
        }

        if (this.sourceTarget.getAttribute('aria-invalid') === 'true') {
            this.surface.setAttribute('aria-invalid', 'true');
        }

        this.sync = () => {
            this.sourceTarget.value = this.surface.innerHTML;
        };

        this.paste = (event) => this.onPaste(event);

        this.surface.addEventListener('input', this.sync);
        this.surface.addEventListener('blur', this.sync);
        this.surface.addEventListener('paste', this.paste);

        this.element.insertBefore(this.surface, this.sourceTarget);
        this.sourceTarget.hidden = true;
        this.barTarget.hidden = false;
    }

    disconnect() {
        if (this.surface === undefined) {
            return;
        }

        /*
         * SYNC ONE LAST TIME. Turbo replaces the page body on navigation, and a disconnect that
         * dropped the surface without writing it back would lose whatever was typed since the
         * last input event.
         */
        this.sync();
        this.surface.removeEventListener('input', this.sync);
        this.surface.removeEventListener('blur', this.sync);
        this.surface.removeEventListener('paste', this.paste);
        this.surface.remove();
        this.sourceTarget.hidden = false;
    }

    bold() {
        this.command('bold');
    }

    italic() {
        this.command('italic');
    }

    bullets() {
        this.command('insertUnorderedList');
    }

    numbers() {
        this.command('insertOrderedList');
    }

    /*
     * `prompt` RATHER THAN A DIALOGUE OF OUR OWN. A link needs one string, and a built-in prompt
     * needs no markup, no focus trap and no escape handling — all three of which a hand-built
     * dialogue has to get right to be no worse than this.
     */
    /*
     * WO EIN LINK OEFFNET, ENTSCHEIDET DER BEARBEITER (000-002-0014).
     *
     * ZWEI RUECKFRAGEN STATT EINES EIGENEN DIALOGS, weil die Adresse schon ueber `prompt`
     * abgefragt wird: Ein selbstgebauter Dialog waere das einzige seiner Art in dieser
     * Oberflaeche und muesste Tastaturbedienung, Fokusfalle und Schliessen selbst mitbringen.
     * ADR 0007 schliesst eine Bibliothek dafuer aus.
     *
     * DIE VORGABE IST DAS SELBE FENSTER: Abbrechen bei der zweiten Frage fuehrt dorthin, und das
     * ist die Antwort, die ein redaktioneller Link in aller Regel braucht.
     */
    link() {
        const href = window.prompt('Adresse des Links');

        if (href === null || href.trim() === '') {
            return;
        }

        const neuesTab = window.confirm('Soll der Link in einem neuen Tab oeffnen?\n\nAbbrechen: im selben Fenster.');

        this.command('createLink', href.trim());
        this.applyTarget(href.trim(), neuesTab);
    }

    /*
     * `createLink` KENNT KEIN ZIEL, deshalb wird es danach gesetzt. Gesucht wird ueber die
     * Adresse, weil die Auswahl nach dem Befehl nicht mehr verlaesslich auf dem Link steht.
     */
    applyTarget(href, neuesTab) {
        for (const anker of this.surface.querySelectorAll('a')) {
            if (anker.getAttribute('href') !== href) {
                continue;
            }

            if (neuesTab) {
                anker.setAttribute('target', '_blank');
                anker.setAttribute('rel', 'noopener');
            } else {
                anker.removeAttribute('target');
                anker.removeAttribute('rel');
            }
        }

        this.sync();
    }

    unlink() {
        this.command('unlink');
    }

    /*
     * WHAT IS PASTED IS REDUCED TO WHAT THE SERVER WOULD KEEP, before it lands in the surface.
     *
     * THIS IS CONVENIENCE, NOT A SAFETY MEASURE — the guarantee is and stays `View\RichText`
     * on the server, which runs over every submitted value whatever the browser sent. What this
     * closes is an expectation gap: without it a pasted Word paragraph sits in the surface with
     * its tables and font sizes, looks accepted, and loses them on save with no word about why.
     *
     * THE RULES COME FROM THE SERVER (`rulesValue`, filled by `RichText::clientRules()`), so the
     * element list is not maintained a second time here. Missing rules, unreadable rules and a
     * reduction that throws all mean the same thing: the browser pastes as it always did. A
     * field that cannot filter is better than a field that silently eats what was pasted.
     *
     * PLAIN TEXT IS NOT TOUCHED. Ctrl+Shift+V puts only `text/plain` on the clipboard, so the
     * `text/html` branch never runs and the browser inserts the text itself.
     */
    onPaste(event) {
        const rules = this.rules();

        if (rules === null || event.clipboardData === null) {
            return;
        }

        const html = event.clipboardData.getData('text/html');

        if (html === '') {
            return;
        }

        /*
         * REDUZIERT WIRD VOR `preventDefault()`, und das ist der Punkt dieser Reihenfolge.
         *
         * Andersherum waere das Eingefuegte restlos verloren, sobald hier irgendetwas wirft —
         * der Browser haette nicht eingefuegt, und dieser Code auch nicht. Erst wenn ein
         * Ergebnis vorliegt, wird das native Einfuegen abgebestellt; faellt die Reduktion aus,
         * fuegt der Browser ungefiltert ein. Ungefiltert ist unschoen, leer waere Datenverlust.
         */
        let reduziert;

        try {
            const document_ = new DOMParser().parseFromString(html, 'text/html');

            this.reduce(document_.body, rules, document_);
            reduziert = document_.body.innerHTML;
        } catch (error) {
            return;
        }

        event.preventDefault();
        this.command('insertHTML', reduziert);
    }

    /*
     * THE RULES, PARSED ONCE PER PASTE AND NEVER CACHED ACROSS ONE.
     *
     * Turbo can replace the element under this controller, and a cached object would then belong
     * to the previous page. Parsing a few hundred bytes on a paste costs nothing.
     */
    rules() {
        if (this.rulesValue === '') {
            return null;
        }

        try {
            const parsed = JSON.parse(this.rulesValue);

            /* `typeof null` ist ebenfalls 'object' — ohne die zweite Haelfte kaeme `allowed: null` durch. */
            return parsed !== null && typeof parsed.allowed === 'object' && parsed.allowed !== null
                ? parsed
                : null;
        } catch (error) {
            return null;
        }
    }

    /*
     * THE SAME THREE OUTCOMES THE SERVER HAS, in the same order: an element whose content is not
     * prose goes with its content, `b` and `i` become `strong` and `em`, an allowed element keeps
     * only its listed attributes, and everything else is unwrapped so its text survives.
     *
     * ITERATED OVER A SNAPSHOT of the children, because unwrapping moves nodes into the list
     * that is being walked.
     */
    reduce(parent, rules, document_) {
        for (const node of Array.from(parent.childNodes)) {
            if (node.nodeType === Node.COMMENT_NODE) {
                node.remove();
                continue;
            }

            if (node.nodeType !== Node.ELEMENT_NODE) {
                continue;
            }

            const name = node.tagName.toLowerCase();

            if ((rules.dropped || []).indexOf(name) !== -1) {
                node.remove();
                continue;
            }

            const renamed = (rules.renamed || {})[name];
            const element = renamed === undefined ? node : this.rename(node, renamed, document_);
            const kept = rules.allowed[renamed === undefined ? name : renamed];

            if (kept === undefined) {
                this.reduce(element, rules, document_);
                this.unwrap(element);
                continue;
            }

            for (const attribute of Array.from(element.attributes)) {
                if (kept.indexOf(attribute.name.toLowerCase()) === -1) {
                    element.removeAttribute(attribute.name);
                }
            }

            this.applyLinkRule(element, rules);
            this.reduce(element, rules, document_);
        }
    }

    /*
     * DIESELBE PAARUNG WIE AUF DEM SERVER, aus derselben Quelle gelesen (`rules.link`). Ohne sie
     * bliebe ein eingefuegtes `target` stehen, das der Server danach wegnimmt oder um `rel`
     * ergaenzt — und was der Bearbeiter nach dem Einfuegen sieht, waere nicht mehr das, was
     * gespeichert wird.
     */
    applyLinkRule(element, rules) {
        if (element.tagName.toLowerCase() !== 'a' || rules.link === undefined) {
            return;
        }

        if (element.getAttribute('target') !== rules.link.target) {
            element.removeAttribute('target');
            element.removeAttribute('rel');

            return;
        }

        element.setAttribute('rel', rules.link.rel);
    }

    rename(node, name, document_) {
        const replacement = document_.createElement(name);

        while (node.firstChild !== null) {
            replacement.appendChild(node.firstChild);
        }

        node.replaceWith(replacement);

        return replacement;
    }

    unwrap(element) {
        element.replaceWith(...Array.from(element.childNodes));
    }

    /*
     * THE SURFACE IS FOCUSED FIRST. A toolbar button takes the focus on mousedown in some
     * browsers, and `execCommand` without a selection in the editable area does nothing at all —
     * the button would look broken rather than inert.
     */
    command(name, argument = undefined) {
        this.surface.focus();
        document.execCommand(name, false, argument);
        this.sync();
    }
}
