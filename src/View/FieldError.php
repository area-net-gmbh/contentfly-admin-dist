<?php

declare(strict_types=1);

namespace Areanet\ContentflyAdmin\View;

/**
 * The one place that turns a core error entry into something a form can show.
 *
 * THIS CLASS EXISTS BECAUSE THE CORE CANNOT ANSWER THE QUESTION. An error entry is
 * `{code, detail, type, context}` and names **no field** (gap L19); the field's name appears
 * only inside the free text of `context.value`. On top of that `errors` is always filled with
 * exactly one entry (L20), and for a `ContentflyException` `detail` is the same message key as
 * `code`, so there is no human-readable sentence to show either (L21). All three are recorded
 * in `an_project/docs/schema-vertrag.md` §4.4.
 *
 * SO THE FIELD IS GUESSED, AT EXACTLY ONE PLACE, AND THAT IS THE POINT. ADR 0014 settled it as
 * best effort with a fallback: `property()` reads the `Entity::field` prefix the core's types
 * happen to write, and when it does not match, the caller shows the message above the form
 * instead. **This is deliberately brittle** — the text is an English display string, and the
 * moment somebody in the core rephrases it the prefix can disappear. Keeping the parse in one
 * method is what makes that a single known risk instead of a scattered one, and
 * `tools/harness-formular-pruefen.php` is what makes it fail loudly on a core update rather
 * than quietly at an editor.
 *
 * THE GUESS IS GATED ON THE FORM'S OWN FIELDS. A parsed name is only accepted when the form
 * actually offers that property, so a changed message, a differently shaped `context.value` or
 * an error about something else can never attach a message to a field that is not there — the
 * worst case stays "shown above the form".
 *
 * THE GERMAN TEXTS ARE THE PACKAGE'S OWN, and they have to be: `detail` is a message key, not a
 * sentence. An unknown key gets a general sentence and never the raw key — `contentfly_general_
 * invalid_params` on screen is not an error message, it is a leak of an internal name.
 */
final class FieldError
{
    /**
     * Message key → what an editor is told.
     *
     * ONLY THE KEYS A SAVE CAN ACTUALLY REACH. The core defines some three dozen; most belong to
     * installation, plugins, tokens or the sign-in path and will never come out of `insert` or
     * `update`. Listing them all would suggest a completeness that nothing checks — anything
     * missing lands on `FALLBACK`, which is a correct answer rather than a wrong one.
     */
    private const TEXTS = array(
        'contentfly_general_invalid_params'          => 'Die Eingabe ist in diesem Feld nicht zulässig.',
        'contentfly_general_missing_params'          => 'Diese Angabe wird benötigt.',
        'contentfly_general_invalid_date'            => 'Das Datum ist nicht lesbar.',
        'contentfly_general_invalid_entity'          => 'Diese Datenart kann so nicht gespeichert werden.',
        'contentfly_general_unknown_entity'          => 'Diese Datenart ist dem Grundsystem nicht bekannt.',
        'contentfly_general_unknown_property'        => 'Dieses Feld gibt es an dieser Datenart nicht.',
        'contentfly_general_property_not_exists'     => 'Dieses Feld gibt es an dieser Datenart nicht.',
        'contentfly_general_not_found'               => 'Der Datensatz wurde nicht gefunden. Vielleicht hat ihn jemand anderes gelöscht.',
        'contentfly_general_access_denied'           => 'Für diese Änderung fehlt die Berechtigung.',
        'contentfly_general_permission_denied'       => 'Für diese Änderung fehlt die Berechtigung.',
        'contentfly_general_ressource_already_exists' => 'Ein Datensatz mit diesen Angaben existiert bereits.',
        'contentfly_general_user_already_exists'     => 'Dieser Benutzername ist bereits vergeben.',
        'contentfly_general_invalid_password'        => 'Das Passwort erfüllt die Anforderungen nicht.',
        'contentfly_general_token_too_weak'          => 'Das Passwort ist zu schwach.',
        'contentfly_general_admin_not_deletable'     => 'Dieser Zugang lässt sich nicht löschen.',
        'contentfly_general_internal_error'          => 'Im Grundsystem ist ein Fehler aufgetreten. Die Änderung wurde nicht gespeichert.',
        'contentfly_i18n_missing_lang_param'         => 'Für diese Datenart muss eine Sprache angegeben werden.',
        'contentfly_i18n_permission_denied'          => 'Für diese Sprache fehlt die Berechtigung.',
        'contentfly_i18n_translations_exists'        => 'Für diese Sprache gibt es diesen Datensatz schon.',
        'contentfly_i18n_undefined_languages'        => 'Es ist keine Sprache konfiguriert.',
    );

    /** What an unknown key says. Never the key itself. */
    private const FALLBACK = 'Das Grundsystem hat die Eingabe abgelehnt, ohne zu sagen, welches Feld es betrifft. Sieh die Pflichtfelder durch und speichere erneut.';

    /**
     * What a rejection without any readable envelope says.
     *
     * IT NAMES THE LIMIT OF ITS OWN KNOWLEDGE AND OFFERS THE LIKELY CAUSE OF *THAT LIMIT*, never
     * a cause for the rejection -- ADR 0041, whose last consequence recorded this very wording as
     * deliberately left behind. The distinction is the whole point: why no reason arrived is
     * measured (the core answers an HTML error page instead of an envelope while `APP_DEBUG` is
     * on -- gap `L37`), while why the save was refused is exactly what got lost. Naming the
     * second would be the invention ADR 0041 was written against; naming the first is the one
     * thing that makes the message actionable, because it tells whoever receives the report what
     * to change (000-005-0004, where the pilot saw this sentence for a plain unique conflict).
     *
     * AND IT NO LONGER SAYS "THEN IT IS NOT YOUR INPUT". That sentence stood here for a year and
     * is an unproven claim -- in the very case that prompted this rewrite it was false: the empty
     * slug *was* the input, and filling the field makes the save go through, which this task's
     * gate measures. With `readable = false` the reason is unknown, so a genuine field error is
     * just as possible, and the old wording talked the editor out of the one thing that helps.
     * Found by the counter-check of 000-005-0004.
     */
    private const UNREADABLE = 'Das Speichern wurde abgelehnt, aber die Antwort des Grundsystems war nicht auswertbar — einen Grund, der sich einem Feld zuordnen lässt, nennt sie nicht. Sieh die Pflichtfelder durch und auch die Felder, die einen eindeutigen Wert brauchen, und speichere erneut. Möglich ist auch, dass der Debug-Modus des Grundsystems eingeschaltet ist, denn dann antwortet es eine Fehlerseite statt einer auswertbaren Meldung; belegt ist das hier nicht — gib den Hinweis dann an die Administration weiter.';

    /**
     * Message keys that are never about one field, whatever their context looks like.
     *
     * A REFUSED RIGHT IS ABOUT THE OPERATION, NOT ABOUT AN INPUT. Pinning "Für diese Änderung
     * fehlt die Berechtigung" to one field tells the editor that the other eleven were fine and
     * sends them looking for a typo they did not make.
     *
     * AND THE CONTEXT CANNOT BE TRUSTED HERE, which is the measured half of this. The core
     * throws its permission refusals with `context.value` set to `"$entityShortName::$id"` —
     * `Classes/Api.php:115`, `:284`, `:290` — and that is the *same shape* a type error uses for
     * `Entity::property`. The two are indistinguishable by pattern, so a record whose id happens
     * to match a property name would park a permission message at that field. Deciding by code
     * removes the whole class of mistake instead of betting on ids and property names never
     * colliding.
     */
    private const NEVER_AT_A_FIELD = array(
        'contentfly_general_access_denied',
        'contentfly_general_permission_denied',
        'contentfly_i18n_permission_denied',
    );

    /**
     * Message keys whose context names the PROPERTY first, not the entity.
     *
     * THE CORE WRITES TWO SHAPES INTO ONE FIELD, and no pattern tells them apart. Its types write
     * `Entity::property` -- that is what `property()` below is built on. The `unique` refusal of
     * `Api::doInsert()` writes `"$property::$value"`, the other way round; with an empty value
     * that is `"slug::"`. Read by the general rule, `Entity::property` would make `slug` the
     * entity and the value the property, and a refusal would land at whatever field happens to
     * share its name with the submitted text.
     *
     * SO THIS DECIDES BY CODE, like `NEVER_AT_A_FIELD` above and for the same reason: a code is
     * a stable identifier, a shape is a guess. Core gap `L42`
     * (`an_project/docs/schema-vertrag.md`, section 13.4); measured at the harness on 04.12.2026
     * against `v2.5.0`.
     *
     * BUT THE CODE ALONE IS NOT ENOUGH, AND THAT IS WHY `$insert` EXISTS. The core throws this
     * one code from four places, and only one of them names the colliding field:
     *
     * - `Api::doInsert()`, the pre-check -- inside the per-property loop, so `$property` IS the
     *   field that collided. The only trustworthy one.
     * - `Api::doInsert()`, the catch of the database index -- the entity's short name alone, no
     *   `::`. Harmless: the pattern finds nothing and the message stays at the form, which is the
     *   correct answer, because which key collided is only in MySQL's text and that never leaves
     *   the core's log (13.1).
     * - `Api::doUpdate()`, the catch of the database index -- `"$property::$value"` built from
     *   **leftovers of two different loops**: `$property` is whatever the schema loop ended on,
     *   `$value` whatever the data loop ended on. Neither has anything to do with the collision,
     *   and `doUpdate()` has no pre-check at all, so *every* update collision comes through here.
     *   The shape is identical to the first one, so no pattern can tell them apart.
     * - `Api::doUpdate()`, the `PIM\File` branch -- a record id, no `::`. Harmless like the
     *   second.
     *
     * THE THIRD ONE IS LATENT, NOT ACTIVE, AND THE DIFFERENCE IS WORTH WRITING DOWN because it
     * decides what the gate can prove. Measured on 04.12.2026: the schema loop of
     * `Harness\FeldtypBaum` ends on `groups` -- the last of the base entity's own fields, which
     * come after the configured ones. No form offers it, so `property()` finds no match and the
     * message stays at the form even without the `$insert` guard. That holds for every entity
     * whose schema ends in a base field, which is all of them here. So the guard fixes nothing
     * that is broken today; it removes the bet that the base class keeps appending last. That is
     * the same reasoning `NEVER_AT_A_FIELD` above is built on, and the same reason it decides by
     * code rather than by shape. Found by the counter-check of 000-005-0004.
     *
     * WHAT SEPARATES THEM IS NOT IN THE ANSWER BUT IN THE QUESTION: the caller knows whether it
     * called `insert` or `update`. So the reversed shape is read **only for an insert**, and the
     * default is not to read it. `FileController` only ever updates and therefore keeps the
     * default; `FormController::reject()` passes `$id === null`, the same discriminator
     * `save()` uses to tell the two sentences apart.
     */
    private const PROPERTY_FIRST = array(
        'contentfly_general_ressource_already_exists',
    );

    /**
     * The property one error belongs to, or `null` when it cannot be told.
     *
     * The core's types write `Entity::property — explanation` into `context.value`; the example
     * verified at the harness is
     * `Harness\Feldtyp::status — "gibtsnicht" is not one of the allowed options (…)`. Only the
     * part before `::` and the name after it are read, and the name has to be one the form
     * offers.
     *
     * A key from `NEVER_AT_A_FIELD` answers `null` before the context is read at all.
     *
     * @param array<string,mixed>|null $error      One entry of the envelope's `errors`
     * @param list<string>             $properties The properties this form actually shows
     * @param bool                     $insert     Whether the call that was refused was an
     *                                             `insert`. Only then is the reversed context
     *                                             shape of `PROPERTY_FIRST` trustworthy; see
     *                                             there. Defaults to the safe answer.
     */
    public static function property(?array $error, array $properties, bool $insert = false): ?string
    {
        if ($error === null) {
            return null;
        }

        $code = $error['code'] ?? null;

        if (is_string($code) && in_array($code, self::NEVER_AT_A_FIELD, true)) {
            return null;
        }

        $context = $error['context'] ?? null;
        $value   = is_array($context) ? ($context['value'] ?? null) : null;

        if (!is_string($value) || $value === '') {
            return null;
        }

        /*
         * THE REVERSED SHAPE IS READ FIRST, AND ONLY FOR ITS OWN CODES. The property name is
         * unqualified, so `[A-Za-z0-9_]+` without a backslash is deliberate: a namespaced
         * `Harness\FeldtypBaum` cannot match it, which is what keeps the entity-only second path
         * of the same code (see `PROPERTY_FIRST`) from being read as a property.
         */
        if ($insert && is_string($code) && in_array($code, self::PROPERTY_FIRST, true)) {
            if (preg_match('/^([A-Za-z0-9_]+)::/', $value, $match) !== 1) {
                return null;
            }

            return in_array($match[1], $properties, true) ? $match[1] : null;
        }

        if (preg_match('/^[A-Za-z0-9_\\\\]+::([A-Za-z0-9_]+)/', $value, $match) !== 1) {
            return null;
        }

        return in_array($match[1], $properties, true) ? $match[1] : null;
    }

    /**
     * What the editor is told, in German. Never empty, never a message key.
     *
     * @param array<string,mixed>|null $error    One entry of the envelope's `errors`
     * @param bool                     $readable Whether an envelope could be read at all
     */
    /**
     * Der Hinweis, dass der Core immer nur einen Punkt auf einmal meldet (Luecke L20).
     *
     * ER STEHT HIER UND NICHT IN DER VORLAGE, weil er zu denselben Texten gehoert wie die
     * Meldungen darueber. Zwei Orte fuer dieselbe Sache gehen auseinander, sobald einer von
     * beiden umformuliert wird — und gesehen haette das niemand.
     */
    public const PARTIAL_HINT = 'Das Grundsystem meldet immer nur einen Punkt auf einmal — nach dem Beheben kann beim naechsten Speichern ein weiterer dazukommen.';

    public static function message(?array $error, bool $readable): string
    {
        if (!$readable) {
            return self::UNREADABLE;
        }

        if ($error === null) {
            return self::FALLBACK;
        }

        $code = $error['code'] ?? null;

        /*
         * `code: null` IS THE CORE SAYING "NOTHING TO BRANCH ON" — an unexpected 500. Its
         * `detail` has already been replaced by a fixed message and the original went to the
         * server log (`bootstrap-web.php`), so there is nothing here worth showing and
         * `detail` is not passed through on this path either.
         */
        if (!is_string($code) || $code === '') {
            return self::TEXTS['contentfly_general_internal_error'];
        }

        return self::TEXTS[$code] ?? self::FALLBACK;
    }
}
