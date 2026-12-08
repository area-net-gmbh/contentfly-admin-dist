<?php

declare(strict_types=1);

namespace Areanet\ContentflyAdmin\Asset;

/**
 * The project's own values for the admin's design tokens — the `tokens` option (ADR 0044).
 *
 * WHY THIS EXISTS. The styleguide has promised since v1.0.0 that a project recolours the
 * interface by redeclaring the custom properties of `admin.css` — "neither copy `admin.css` nor
 * replace a template". That promise had no way: `stylesheet` is a single string at nine render
 * sites, no option took a second file or a set of values, and `{% block head %}` is reachable
 * only from a template that extends the layout. The branding layer was complete and unreachable.
 *
 * IT TAKES NAMES, NOT CSS. Every name a project passes has to be one of `TOKENS`, and the value
 * has to pass a narrow character set. That is the difference between this and a custom-CSS field:
 * a field would be a promise about every rule of the stylesheet and would take from the package
 * the freedom to change its own classes. This promises exactly the token layer, which is what
 * the styleguide already documents as the contract.
 *
 * `TOKENS` IS THE WHITELIST AND THE DOCUMENTATION, the double duty `AdminManager::DEFAULTS` does
 * for the options. It is written out and not read from `admin.css`: reading the stylesheet would
 * mean touching the filesystem while `custom/app.php` is being read, which this package promises
 * not to do (ADR 0028 §2) — in every console run and during installation too.
 *
 * THE DRIFT IS LOUD, NOT SILENT. A token added to `admin.css` and forgotten here cannot be
 * overridden, and a project that tries gets a refusal naming the unknown token rather than a
 * value that quietly does nothing. That is the same trade `DEFAULTS` makes for the options.
 */
final class TokenStyle
{
    /**
     * Every custom property declared in the `tokens` layer of `admin.css`, in that file's order.
     *
     * Adding a token to the stylesheet means adding it here, or no project can set it.
     */
    public const TOKENS = array(
        '--admin-text',
        '--admin-background',
        '--admin-accent',
        '--admin-accent-contrast',
        '--admin-accent-on-dark',
        '--admin-rule',
        '--admin-control-rule',
        '--admin-muted',
        '--admin-danger',
        '--admin-danger-surface',
        '--admin-danger-text',
        '--admin-hover-dim',
        '--admin-surface',
        '--admin-control-surface',
        '--admin-surface-sunken',
        '--admin-text-soft',
        '--admin-sidebar-background',
        '--admin-sidebar-text',
        '--admin-sidebar-muted',
        '--admin-sidebar-rule',
        '--admin-sidebar-active-background',
        '--admin-sidebar-active-text',
        '--admin-focus',
        '--admin-focus-inverse',
        '--admin-link',
        '--admin-success',
        '--admin-success-surface',
        '--admin-success-text',
        '--admin-notice-surface',
        '--admin-notice-rule',
        '--admin-space-1',
        '--admin-space-2',
        '--admin-space-3',
        '--admin-space-4',
        '--admin-space-5',
        '--admin-space-6',
        '--admin-space-7',
        '--admin-radius-sm',
        '--admin-radius-md',
        '--admin-radius-lg',
        '--admin-radius-pill',
        '--admin-font',
        '--admin-font-display',
        '--admin-font-mono',
        '--admin-size-xs',
        '--admin-size-sm',
        '--admin-size-base',
        '--admin-size-md',
        '--admin-size-lg',
        '--admin-size-xl',
        '--admin-weight-normal',
        '--admin-weight-medium',
        '--admin-weight-bold',
        '--admin-leading-tight',
        '--admin-leading-normal',
        '--admin-shadow-sm',
        '--admin-shadow-md',
        '--admin-shadow-overlay',
        '--admin-brand-logo-max-height',
        '--admin-layer-drawer',
        '--admin-list-max-height',
        '--admin-field-max',
        '--admin-sidebar-width',
        '--admin-topbar-height',
    );

    /**
     * The characters a value may consist of.
     *
     * THIS IS WHAT MAKES THE RAW OUTPUT SAFE, and it is the same stance `Importmap` takes with
     * `JSON_HEX_TAG`: the value is checked where the project looks at it, then printed without
     * escaping. Escaping is not an option here — a `<style>` element is raw text, so an escaped
     * `&quot;` would land in the CSS as those six characters and break a font stack.
     *
     * WHAT IS EXCLUDED AND WHY: `<` and `>` so nothing can reach `</style>`, `;` and `{` `}` so
     * one value cannot become two declarations or a rule of its own, `@` so it cannot become an
     * at-rule, the backslash so no CSS escape has to be reasoned about, and `*` so no value can
     * open a comment. `/` has to stay — `rgb(… / …%)` needs it — so the asterisk is what keeps
     * `/*` out of reach; an unterminated comment would swallow every declaration behind it and
     * the tokens after it would silently stop working. What is left is what the declared tokens
     * actually need — hex colours, numbers with units, `rgb(… / …%)`, `min()`, and font stacks
     * with their quotes and commas.
     */
    private const VALUE_PATTERN = '~^[A-Za-z0-9 #%(),.+/\'"_-]+$~';

    /**
     * The project's token values, checked.
     *
     * @param mixed $tokens
     *
     * @return array<string,string> in the order of `TOKENS`, so the output is deterministic
     *
     * @throws \InvalidArgumentException on an unknown name or an unusable value
     */
    public static function validate($tokens): array
    {
        if (!is_array($tokens)) {
            throw new \InvalidArgumentException('The option "tokens" must be an array of CSS custom properties, for example ["--admin-accent" => "#005BBB"].');
        }

        $unknown = array_diff(array_keys($tokens), self::TOKENS);
        if ($unknown !== array()) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown token(s) in the option "tokens": %s. Only the custom properties the admin declares can be overridden — see the styleguide for the list.',
                implode(', ', array_map('strval', $unknown))
            ));
        }

        $checked = array();

        foreach (self::TOKENS as $name) {
            if (!array_key_exists($name, $tokens)) {
                continue;
            }

            $value = $tokens[$name];

            if (is_int($value) || is_float($value)) {
                $value = (string) $value;
            }

            if (!is_string($value)) {
                throw new \InvalidArgumentException(sprintf('The token "%s" must be a string value, for example "#005BBB" or "0.5rem".', $name));
            }

            $value = trim($value);

            if ($value === '') {
                throw new \InvalidArgumentException(sprintf(
                    'The token "%s" is empty. Leave it out to keep the admin\'s own value — an empty declaration would make the property resolve to nothing.',
                    $name
                ));
            }

            if (preg_match(self::VALUE_PATTERN, $value) !== 1) {
                throw new \InvalidArgumentException(sprintf(
                    'The token "%s" carries "%s", which contains a character a CSS value may not have here. Allowed are letters, digits, spaces and # %% ( ) , . + / \' " _ - — not < > ; { } @ * or a backslash.',
                    $name,
                    $value
                ));
            }

            $checked[$name] = $value;
        }

        return $checked;
    }

    /**
     * The `<style>` element the layout puts in its head, or an empty string.
     *
     * UNSET MEANS NOTHING AT ALL — no empty element, no second request. The layout prints what
     * this returns and renders nothing when it is empty.
     *
     * IT IS UNLAYERED, AND THAT IS THE MECHANISM. `admin.css` declares its own values inside
     * `@layer tokens`, and an unlayered declaration beats every layered one regardless of
     * specificity or order. A project therefore wins without `!important` and without knowing
     * where in the file the package declared the token (ADR 0043).
     *
     * @param array<string,string> $tokens as `validate()` returned them
     */
    public static function styleTag(array $tokens): string
    {
        if ($tokens === array()) {
            return '';
        }

        $declarations = '';

        foreach ($tokens as $name => $value) {
            $declarations .= $name.':'.$value.';';
        }

        return '<style>:root{'.$declarations.'}</style>';
    }
}
