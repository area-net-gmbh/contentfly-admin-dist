<?php

declare(strict_types=1);

/*
 * CONTENTFLY — der neutrale Token-Satz, der bis 1.3.0 die Vorgabe des Pakets war (000-007-0001).
 *
 * BENUTZUNG — eine Zeile in `custom/app.php`:
 *
 *     'tokens' => require __DIR__ . '/../vendor/areanet/contentfly-admin/presets/contentfly.php',
 *
 * Eigene Abweichungen stehen daneben, nicht in dieser Datei:
 *
 *     'tokens' => array_merge(
 *         require __DIR__ . '/../vendor/areanet/contentfly-admin/presets/contentfly.php',
 *         ['--admin-accent' => '#005BBB']
 *     ),
 *
 * WOFUER ES DIESE DATEI GIBT. Die Vorgabe des Pakets ist seit 1.4.0 das
 * AREA-NET-Erscheinungsbild — das Paket wird von AREA-NET ausgeliefert, also ist das der
 * Normalfall. Eine Installation, die nicht nach AREA-NET aussehen soll, braucht damit einen Weg
 * zurueck, und zwar denselben Weg, den jedes andere Branding auch nimmt: eine Zeile, 33 Werte,
 * keine Kopie von `admin.css`.
 *
 * ES IST KEIN „NEUTRALER" SATZ IM SINNE VON FARBLOS. Die Werte sind aus dem Contentfly-Logo
 * ausgelesen: `#E1001A` traegt dort rund 40 Prozent der sichtbaren Pixel (Vogel und „FLY"),
 * `#1A171B` rund 25 Prozent („CONTENT"). Wer eine eigene Marke hat, setzt sie daneben oder
 * schreibt sich einen eigenen Satz — dieser hier ist die Marke des Cores, nicht die Abwesenheit
 * einer Marke.
 *
 * DIE DATEI GIBT NUR EIN ARRAY ZURUECK — keine URL, keine weitere Option, keinen Seiteneffekt;
 * aus demselben Grund wie `area-net.php`: `custom/app.php` wird gelesen, bevor der
 * `AdminManager` existiert, also kennt hier niemand die Asset-Adresse des Pakets.
 *
 * WAS SIE NICHT ZURUECKNIMMT, und das ist der Unterschied zu „Fassung 1.3.0 wiederherstellen":
 *
 * - **Logo, Favicon und Schriftdateien.** Die liefert das Paket seit 1.4.0 als Vorgabe aus
 *   (Optionen `brand` und `fonts`). Wer sie nicht will, setzt sie leer — `'brand' => ['logo' =>
 *   '', 'logoInverse' => '', 'favicon' => '']` und `'fonts' => []` — oder auf die eigenen.
 *   Ein Token-Satz kann das nicht, er faerbt nur.
 * - **Die Fehlerfarben** (`--admin-danger*`). Die standen schon vor 1.4.0 in `admin.css` und
 *   stehen unveraendert dort; dieser Satz hat sie nie gesetzt.
 *
 * JEDER KONTRASTWERT UNTEN IST NACHGERECHNET (WCAG 2.1 relative Luminanz): 4.5:1 fuer Text
 * (1.4.3), 3:1 fuer die Begrenzung eines Bedienelements (1.4.11).
 */

return [
    /*
     * MARKE. Das Rot des Logos. Weisse Schrift darauf erreicht 4.98:1 und haelt damit 1.4.3.
     *
     * ALS LINKFARBE TRAEGT ES NICHT, und das ist der eine Messwert, an dem dieser Satz sich von
     * der AN-Vorgabe unterscheidet: `#E1001A` auf `#F5F3F1` ergibt 4.49976:1 und liegt damit
     * unter 4.5:1 (017-000-0001). Deshalb ist `--admin-link` auch hier nicht gesetzt und bleibt
     * auf `var(--admin-text)`.
     *
     * `--admin-accent-on-dark` BLEIBT HIER `var(--admin-accent)`, also genau der Zustand vor
     * 1.4.0: die Seitenleiste dieses Satzes ist das Schriftschwarz `#1A171B`, und `#E1001A`
     * steht darauf bei 3.57:1 — ueber den 3:1 aus 1.4.11. Einen zweiten Wert braucht dieser
     * Satz deshalb nicht.
     *
     * `--admin-hover-dim` IST EIN FAKTOR UND KEINE FARBE. 0.92 war die Vorgabe des Pakets;
     * `tools/harness-asset-pruefen.php` verlangt, dass jede Verwendung die Form
     * `filter: brightness(var(--admin-hover-dim))` hat.
     */
    '--admin-accent'          => '#E1001A',
    '--admin-accent-contrast' => '#ffffff',
    '--admin-accent-on-dark'  => 'var(--admin-accent)',
    '--admin-hover-dim'       => '0.92',

    /*
     * FLAECHEN. Die Arbeitsflaeche ist ein warmes Hellgrau, Karten und Listen stehen weiss
     * darauf, zurueckgesetzte Flaechen nehmen einen kaum abgesetzten Ton.
     *
     * `--admin-rule` traegt Trennlinien und Kartenrahmen; 1.31:1 auf Weiss ist Absicht und
     * keine Luecke — eine Kartenkante ist Dekoration, keine Begrenzung eines Bedienelements.
     */
    '--admin-background'     => '#F5F3F1',
    '--admin-surface'        => '#ffffff',
    '--admin-surface-sunken' => '#FAF8F7',
    '--admin-rule'           => '#E4E0DC',

    /*
     * BEDIENELEMENTE. Dieser Satz teilt Feldrahmen und Kartenrahmen, und das ist die Vorgabe,
     * die bis 1.3.0 galt: `var(--admin-rule)`. Eine CI, die am Feld einen deutlich dunkleren
     * Rahmen zeichnet, setzt die beiden Werte getrennt — dieser Satz braucht es nicht, weil
     * sein Rahmen auf Kartenniveau gezeichnet ist.
     */
    '--admin-control-rule'    => 'var(--admin-rule)',
    '--admin-control-surface' => 'var(--admin-surface)',

    /*
     * TEXT. Das Schriftschwarz des Logos: 16.05:1 auf der Arbeitsflaeche, 17.76:1 auf einer
     * weissen Karte. `--admin-text-soft` steht bei 8.39:1, `--admin-muted` bei 4.81:1 — beide
     * auf der Arbeitsflaeche, beide ueber 4.5:1.
     */
    '--admin-text'      => '#1A171B',
    '--admin-text-soft' => '#4A4648',
    '--admin-muted'     => '#6E6A6C',

    /*
     * SEITENLEISTE. Sie traegt das Schriftschwarz des Logos, nicht ein eigenes Dunkel: 11.87:1
     * fuer den Text, 4.85:1 fuer den gedaempften Eintrag, Weiss auf dem aktiven Eintrag bei
     * 14.89:1.
     *
     * `--admin-sidebar-rule` IST HIER EINE FESTE FARBE und nicht halbtransparent. Beide
     * Flaechen dieses Satzes liegen dicht zusammen (`#1A171B` und `#2A262B`), also sitzt ein
     * fester Ton auf beiden.
     */
    '--admin-sidebar-background'        => '#1A171B',
    '--admin-sidebar-active-background' => '#2A262B',
    '--admin-sidebar-text'              => '#D6D2D4',
    '--admin-sidebar-muted'             => '#8A8488',
    '--admin-sidebar-active-text'       => '#ffffff',
    '--admin-sidebar-rule'              => '#302C31',

    /*
     * FOKUS. Das Schriftschwarz als Fokusrahmen: 16.05:1 auf der Arbeitsflaeche, weit ueber den
     * 3:1 aus 1.4.11. Auf der dunklen Leiste waere es unsichtbar, dort gilt
     * `--admin-focus-inverse`: Weiss auf `#1A171B` sind 17.76:1.
     */
    '--admin-focus'         => '#1A171B',
    '--admin-focus-inverse' => '#ffffff',

    /*
     * RUECKMELDUNG. Gruen fuer den Erfolg. Der Ton steht bei 4.48:1 auf der zugehoerigen
     * Flaeche — das ist knapp unter 4.5:1 und genau deshalb gibt es `--admin-success-text`
     * daneben, der mit 6.79:1 den Text traegt; `--admin-success` faerbt Rahmen und Zeichen,
     * nicht den Satz. Der Hinweisrahmen `#E43E16` erreicht 3.77:1 auf der Hinweisflaeche und
     * haelt damit 1.4.11.
     */
    '--admin-success'         => '#1A7F4B',
    '--admin-success-surface' => '#E8F5EE',
    '--admin-success-text'    => '#11603A',
    '--admin-notice-surface'  => '#FDF0EC',
    '--admin-notice-rule'     => '#E43E16',

    /*
     * RADIEN. Zuruckhaltender als die AN-Vorgabe — 6 px am Knopf, 10 px an der Karte.
     */
    '--admin-radius-sm' => '6px',
    '--admin-radius-md' => '10px',
    '--admin-radius-lg' => '14px',

    /*
     * SCHRIFT: SYSTEMSTACK, KEINE WEBSCHRIFT. Das war bis 1.3.0 die Vorgabe und ist der
     * eigentliche Grund, diesen Satz einzubinden, wenn ein Projekt keine Schriftdateien
     * ausliefern will: der Stack trifft auf jeder Zielplattform eine Schrift, die der Leser
     * ohnehin gewohnt ist. `--admin-font-display` zeigt auf dieselbe Familie — dieser Satz
     * fuehrt nur eine Schrift.
     *
     * DAZU GEHOERT `'fonts' => []`. Ohne das laedt das Paket weiterhin seine eigenen Dateien
     * und deklariert `@font-face`-Regeln fuer Familien, die hier niemand nennt.
     */
    '--admin-font'         => 'system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
    '--admin-font-display' => 'var(--admin-font)',

    /*
     * GERUEST. Die Leiste traegt hier ein schmaleres Zeichen als die AN-Wortmarke und kommt mit
     * weniger Breite aus; die Logoschranke ist entsprechend hoeher, weil das Paket die Datei
     * eines fremden Projekts nicht kennt.
     */
    '--admin-sidebar-width'         => '15.5rem',
    '--admin-brand-logo-max-height' => '2.5rem',
];
