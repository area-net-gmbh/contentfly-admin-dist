<?php

declare(strict_types=1);

/*
 * AREA-NET — der Token-Satz des Erscheinungsbilds (017-002-0003).
 *
 * SEIT 1.4.0 IST DIESER SATZ DIE VORGABE DES PAKETS (000-007-0001). Er steht Wert fuer Wert in
 * `@layer tokens` von `public/admin.css`, mit derselben Begruendung an derselben Stelle. Diese
 * Datei ist damit **wirkungslos, aber nicht kaputt**: sie gibt weiterhin genau diese 33 Werte
 * zurueck, also bricht ein Projekt nicht, das die `require`-Zeile von vor 1.4.0 noch stehen hat
 * — es setzt dann Werte, die ohnehin gelten. Das ist der Grund, warum die Datei bleibt.
 *
 * WER DEN NEUTRALEN SATZ WILL, nimmt `presets/contentfly.php` — das ist jetzt der Weg, der
 * etwas tut.
 *
 * BENUTZUNG — eine Zeile in `custom/app.php`, die nur noch zweierlei nuetzt: als Grundlage fuer
 * ein `array_merge` mit eigenen Abweichungen, und als ausdruecklicher Beleg im Projekt, dass
 * dieses Branding gewollt ist und nicht zufaellig die Vorgabe war:
 *
 *     'tokens' => require __DIR__ . '/../vendor/areanet/contentfly-admin/presets/area-net.php',
 *
 * Eigene Abweichungen stehen daneben, nicht in dieser Datei:
 *
 *     'tokens' => array_merge(
 *         require __DIR__ . '/../vendor/areanet/contentfly-admin/presets/area-net.php',
 *         ['--admin-sidebar-width' => '19rem']
 *     ),
 *
 * DIE DATEI GIBT NUR EIN ARRAY ZURUECK — keine URL, keine weitere Option, keinen Seiteneffekt.
 * Das ist keine Stilfrage, sondern der Zeitpunkt: `custom/app.php` wird gelesen, bevor der
 * `AdminManager` existiert. Eine Adresse, die auf die Asset-Route des Pakets zeigt, kennt sie
 * hier also niemand, und eine Datei, die so tut, als kenne sie eine, wuerde eine falsche
 * schreiben.
 *
 * DIE ASSETS BRAUCHT EIN AN-PROJEKT SEIT 1.4.0 NICHT MEHR ZU SCHREIBEN (000-007-0002 und
 * 000-007-0003): das Paket liefert Logo, Favicon und die zwei Schriftdateien selbst aus und gibt
 * `brand` und `fonts` darauf vor. Der Block unten ist damit nur noch das Muster fuer ein
 * Projekt, das eigene Dateien an deren Stelle setzen will — etwa ein Logo mit Zusatz oder eine
 * hoehere Favicon-Aufloesung:
 *
 *     'brand' => [
 *         'logo'        => '/brand/logo-area-net-dunkel.svg',   // dunkle Schrift, helle Flaeche
 *         'logoInverse' => '/brand/logo-area-net-weiss.svg',    // weisse Schrift, dunkle Leiste
 *         'favicon'     => '/brand/favicon-area-net.svg',       // Safari: die PNG-Fassung
 *     ],
 *     'fonts' => [
 *         ['family' => 'Inter',             'url' => '/brand/inter-v20-latin-variable.woff2',       'weight' => '100 900'],
 *         ['family' => 'Plus Jakarta Sans', 'url' => '/brand/plus-jakarta-sans-v12-latin-600.woff2', 'weight' => '600'],
 *     ],
 *
 * JEDER WERT HIER GEHT DURCH `Asset\TokenStyle::validate()` wie ein handgeschriebener Satz —
 * ein Tippfehler im Namen wirft beim Anlegen des Managers und nennt ihn. Das gilt unveraendert,
 * auch wenn die Werte dieselben sind wie die der Vorgabe.
 *
 * JEDER KONTRASTWERT UNTEN IST NACHGERECHNET (WCAG 2.1 relative Luminanz), nicht abgeschrieben.
 * Die Schwellen: 4.5:1 fuer Text (1.4.3), 3:1 fuer die Begrenzung eines Bedienelements (1.4.11).
 *
 * WAS BEWUSST FEHLT:
 *
 * - **Die Groessenleiter und die Schriftgewichte.** Die CI zeichnet 16/18 px Fliesstext und
 *   eine 60-px-h1 — Werte fuer eine Marketing-Strecke. Eine Tabellenoberflaeche lebt von
 *   Dichte; die Leiter des Admin bleibt, und das ist eine Entscheidung des Epics, kein
 *   Vergessen.
 * - **Die Fehlerfarben** (`--admin-danger*`). Markenrot `#c50a33` und das Fehlerrot des Pakets
 *   `#8C1D18` stehen bei 1.50:1 zueinander — die Tonwert-Trennung, auf die das Stylesheet
 *   baut, traegt unter diesem Branding nicht mehr. Das ist ein offener Befund (017-003-0001)
 *   und wird nicht hier mit einem geratenen Wert zugedeckt.
 */

return [
    /*
     * MARKE. `--admin-accent` ist das CI-Markenrot. Weisse Schrift darauf erreicht 6.06:1 und
     * haelt damit 1.4.3 mit Abstand.
     *
     * `--admin-accent-on-dark` IST DER GRUND, WARUM ES DIESEN TOKEN GIBT: auf der dunkelblauen
     * Leiste kommt `#c50a33` nur auf 2.43:1 und verfehlt die 3:1 aus 1.4.11 — der Strich am
     * aktiven Menueeintrag waere eine Begrenzung, die man nicht sieht. Die CI fuehrt fuer
     * genau diesen Fall `#d44766`, und das sind 3.43:1.
     *
     * `--admin-hover-dim` IST EINE ANNAEHERUNG UND KEIN CI-WERT. Der Token ist ein
     * Helligkeitsfaktor; der gedrueckte Ton der CI `#aa1733` ist aus `#c50a33` per
     * `brightness()` nicht zu erreichen. 0.86 landet bei rund `#a90823` — nah genug, und die
     * Abweichung ist im Epic bewusst in Kauf genommen.
     */
    '--admin-accent'          => '#c50a33',
    '--admin-accent-contrast' => '#ffffff',
    '--admin-accent-on-dark'  => '#d44766',
    '--admin-hover-dim'       => '0.86',

    /*
     * FLAECHEN. Die Arbeitsflaeche ist das CI-Hellgrau, Karten und Listen stehen weiss darauf,
     * zurueckgesetzte Flaechen (Tabellenkopf, Zeilenleiste) nehmen den Chip-Ton.
     *
     * `--admin-rule` traegt Trennlinien und Kartenrahmen. 1.18:1 auf Weiss ist Absicht und
     * keine Luecke: eine Kartenkante ist Dekoration, keine Begrenzung eines Bedienelements,
     * und 1.4.11 gilt fuer sie nicht. Was eine Begrenzung ist, steht direkt darunter.
     */
    '--admin-background'     => '#f6f8f9',
    '--admin-surface'        => '#ffffff',
    '--admin-surface-sunken' => '#edf0f2',
    '--admin-rule'           => '#ececec',

    /*
     * BEDIENELEMENTE. Hier gilt 1.4.11, und deshalb hat das Feld einen eigenen, deutlich
     * dunkleren Rahmen als die Karte: `#7c8696` erreicht 3.45:1 auf der Arbeitsflaeche und
     * 3.68:1 auf einer weissen Karte. Mit einem geteilten Token waere das nicht zu haben
     * gewesen — mit `--admin-rule` auf Kartenniveau waere jedes Eingabefeld eine Begrenzung
     * bei 1.18:1 gewesen.
     */
    '--admin-control-rule'    => '#7c8696',
    '--admin-control-surface' => '#f6f8f9',

    /*
     * TEXT. 12.39:1 fuer den Fliesstext, 6.15:1 fuer den Blocktext auf der Arbeitsflaeche
     * (6.55:1 auf einer weissen Karte).
     *
     * `--admin-muted` STEHT ABSICHTLICH NICHT AUF DEM CI-WERT. Die Palette fuehrt als
     * „Gedaempft" `#6b7585`; der erreicht auf der Arbeitsflaeche nur 4.37:1 und verfehlt die
     * 4.5:1 aus 1.4.3 (auf Weiss 4.66:1 — die Schwelle haengt also an der Flaeche, auf der
     * der Text zufaellig steht, und das ist kein Zustand). Genommen wird derselbe Ton wie fuer
     * den Blocktext, der auf beiden Flaechen traegt. Der Token faerbt im Admin auch
     * abgeschaltete Schaltflaechen; die sind von 1.4.3 ausgenommen, aber er faerbt eben nicht
     * nur sie.
     */
    '--admin-text'      => '#303030',
    '--admin-text-soft' => '#555e6c',
    '--admin-muted'     => '#555e6c',

    /*
     * SEITENLEISTE. Das CI-Dunkelblau, der gedrueckte Ton fuer den aktiven Eintrag. Die
     * Textwerte sind die der CI fuer dunkle Flaechen: 8.36:1 und 6.67:1 auf `#10284a`, der
     * aktive Eintrag in Weiss auf `#0a182c` bei 17.80:1.
     *
     * `--admin-sidebar-rule` IST BEWUSST HALBTRANSPARENT. Eine feste Farbe muesste fuer die
     * normale und die gedrueckte Flaeche zugleich stimmen; 12 % Weiss sitzt auf beiden gleich.
     */
    '--admin-sidebar-background'        => '#10284a',
    '--admin-sidebar-active-background' => '#0a182c',
    '--admin-sidebar-text'              => '#b9c4d4',
    '--admin-sidebar-muted'             => '#9fb0c6',
    '--admin-sidebar-active-text'       => '#ffffff',
    '--admin-sidebar-rule'              => 'rgb(255 255 255 / 12%)',

    /*
     * FOKUS. Das CI-Sekundaer als Fokusrahmen: 13.84:1 auf der Arbeitsflaeche, 14.74:1 auf
     * Weiss — weit ueber den 3:1, die 1.4.11 fuer einen Fokusindikator verlangt. Auf der
     * dunklen Leiste waere es unsichtbar, dort gilt `--admin-focus-inverse` (14.74:1).
     */
    '--admin-focus'         => '#10284a',
    '--admin-focus-inverse' => '#ffffff',

    /*
     * RUECKMELDUNG. Der Erfolgston der CI, 6.04:1 auf der zugehoerigen Flaeche. Der
     * Hinweisrahmen `#596a81` erreicht 4.82:1 auf der Hinweisflaeche.
     */
    '--admin-success'         => '#0b6a4a',
    '--admin-success-surface' => '#edf7f2',
    '--admin-success-text'    => '#0b6a4a',
    '--admin-notice-surface'  => '#edf0f2',
    '--admin-notice-rule'     => '#596a81',

    /*
     * RADIEN. Die CI zeichnet am Feld 12 px und am Knopf 8 px. Beide lesen im Admin
     * `--admin-radius-sm`, also traegt der kleinere Wert — ein eigener Radius-Token fuer
     * Felder waere ein Token fuer einen Unterschied, den im Betrieb niemand nennt.
     */
    '--admin-radius-sm' => '8px',
    '--admin-radius-md' => '12px',
    '--admin-radius-lg' => '18px',

    /*
     * SCHRIFT. Die Familien stehen hier, die Dateien liefert seit 1.4.0 das Paket selbst
     * (000-007-0003) — ein Projekt braucht `fonts` nicht mehr zu setzen. Setzt es die Option
     * doch, ersetzt sie die Liste vollstaendig; nennt niemand eine Datei, nennen diese Token
     * eine Schrift, die nur dort erscheint, wo sie ohnehin installiert ist, und der Fallback
     * dahinter faengt das auf.
     */
    '--admin-font'         => '"Inter", system-ui, -apple-system, "Segoe UI", sans-serif',
    '--admin-font-display' => '"Plus Jakarta Sans", system-ui, -apple-system, "Segoe UI", sans-serif',

    /*
     * GERUEST. Die Leiste traegt die AN-Wortmarke und braucht dafuer etwas mehr Breite als die
     * Vorgabe; 1.75 rem Maximalhoehe ist die Hoehe, bei der die Wortmarke bei 273:39 lesbar
     * bleibt und nicht hochskaliert wird.
     */
    '--admin-sidebar-width'         => '17rem',
    '--admin-brand-logo-max-height' => '1.75rem',
];
