<?php

declare(strict_types=1);

namespace Areanet\ContentflyAdmin\Asset;

/**
 * The web fonts to declare — the `fonts` option (017-001-0003), or the package's own two where
 * a project passes none (000-007-0003; the list itself lives in `AdminManager::FONT_FILES`).
 *
 * WHY THIS EXISTS. `TokenStyle` lets a project redeclare `--admin-font`, but a font stack is a
 * list of names: it reaches a font only where that font is already installed on the machine
 * looking at the page. The way to deliver one is `@font-face`, and that is exactly what the
 * token layer cannot carry — `TokenStyle::VALUE_PATTERN` refuses `@`, `{`, `}` and `;` on
 * purpose, because refusing them is what makes the raw output of its `<style>` element safe.
 * A project with a corporate typeface therefore had the branding layer in front of it and no
 * way through it.
 *
 * IT TAKES FIELDS, NOT CSS — the stance `TokenStyle` takes with names. Every key has to be one
 * of `KEYS`, every value passes a narrow check, and this class writes the CSS. The alternative,
 * a field that takes `@font-face` text, would be a promise about every rule a project can write
 * into the admin's head; the styleguide rules that out for the same reason it rules out a free
 * custom-CSS field.
 *
 * WOFF2 AND NOTHING ELSE. Every browser that can run this interface has supported it since
 * 2016, `Asset\MediaTypes` already serves it, and one format means no `format` key, no source
 * list and no decision about fallback order. A URL that does not end in `.woff2` is refused
 * rather than guessed at.
 *
 * `font-display: swap` IS NOT AN OPTION EITHER. It is the only value that keeps the interface
 * readable while the font loads, and an admin that renders invisible text for a second is
 * broken in exactly the way nobody reports.
 */
final class FontFaces
{
    /**
     * The keys one font entry may carry — whitelist and documentation, like `TokenStyle::TOKENS`.
     *
     * `family` and `url` are required; `weight` defaults to `400` and `style` to `normal`.
     */
    public const KEYS = array('family', 'url', 'weight', 'style');

    /**
     * A font family name.
     *
     * THE APOSTROPHE IS EXCLUDED, AND THAT IS THE WHOLE POINT. The name is written into the CSS
     * inside single quotes, so an apostrophe in it would end the string and whatever followed
     * would be read as CSS. Everything a real family name needs is here; `O'Brien Sans` would
     * be refused, and that refusal is cheaper than reasoning about escaping.
     */
    private const FAMILY_PATTERN = '~^[A-Za-z0-9 ._-]+$~';

    /**
     * The shape of a weight: one number, or two separated by a single space.
     *
     * THE SHAPE IS ONLY HALF THE CHECK. `weight()` reads the numbers afterwards, because the
     * range CSS allows is 1–1000 and a pattern that counts digits cannot say that — `9999` has
     * four digits like `1000` does, and `900 100` is two valid numbers in the wrong order.
     */
    private const WEIGHT_PATTERN = '~^[1-9][0-9]{0,3}( [1-9][0-9]{0,3})?$~';

    /** The lowest and highest weight CSS defines (`font-weight`, CSS Fonts 4). */
    private const WEIGHT_MIN = 1;
    private const WEIGHT_MAX = 1000;

    /**
     * The project's font entries, checked.
     *
     * @param mixed $fonts
     *
     * @return list<array{family: string, url: string, weight: string, style: string}>
     *
     * @throws \InvalidArgumentException on an unknown key or an unusable value
     */
    public static function validate($fonts): array
    {
        if (!is_array($fonts)) {
            throw new \InvalidArgumentException('The option "fonts" must be a list of font entries, for example [["family" => "Inter", "url" => "/fonts/inter.woff2"]].');
        }

        $checked = array();

        foreach ($fonts as $index => $font) {
            $where = sprintf('entry %s of the option "fonts"', is_int($index) ? '#'.($index + 1) : '"'.(string) $index.'"');

            if (!is_array($font)) {
                throw new \InvalidArgumentException(sprintf('%s must be an array with the keys %s.', ucfirst($where), implode(', ', self::KEYS)));
            }

            $unknown = array_diff(array_keys($font), self::KEYS);
            if ($unknown !== array()) {
                throw new \InvalidArgumentException(sprintf(
                    'Unknown key(s) in %s: %s. Known are: %s.',
                    $where,
                    implode(', ', array_map('strval', $unknown)),
                    implode(', ', self::KEYS)
                ));
            }

            $checked[] = array(
                'family' => self::family($where, $font['family'] ?? null),
                'url'    => self::url($where, $font['url'] ?? null),
                'weight' => self::weight($where, $font['weight'] ?? '400'),
                'style'  => self::style($where, $font['style'] ?? 'normal'),
            );
        }

        return $checked;
    }

    /**
     * The `@font-face` rules, or an empty string.
     *
     * AN EMPTY LIST MEANS NOTHING AT ALL — no empty element, no request. The layout prints what
     * this returns and renders nothing when it is empty, the same shape `TokenStyle::styleTag()`
     * has. Since 000-007-0003 that is no longer the same case as an *unset* option: `getFonts()`
     * answers that one with the package's own two files, so what arrives here is already the
     * decided list.
     *
     * IT IS UNLAYERED LIKE THE TOKEN BLOCK, and for `@font-face` that does not even matter: an
     * at-rule declaring a font is not a declaration that can lose a cascade. It sits in its own
     * element next to the token block rather than inside it, because the two say different
     * things and a name that covered both would describe neither.
     *
     * @param list<array{family: string, url: string, weight: string, style: string}> $fonts as `validate()` returned them
     */
    public static function styleTag(array $fonts): string
    {
        if ($fonts === array()) {
            return '';
        }

        $rules = '';

        foreach ($fonts as $font) {
            $rules .= sprintf(
                "@font-face{font-family:'%s';font-style:%s;font-weight:%s;font-display:swap;src:url('%s') format('woff2')}",
                $font['family'],
                $font['style'],
                $font['weight'],
                $font['url']
            );
        }

        return '<style>'.$rules.'</style>';
    }

    /** @param mixed $value */
    private static function family(string $where, $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('The key "family" of %s is required and must be a non-empty string, for example "Inter".', $where));
        }

        $value = trim($value);

        if (preg_match(self::FAMILY_PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'The key "family" of %s carries "%s". Allowed are letters, digits, spaces and . _ - — not a quote, which would end the name inside the CSS.',
                $where,
                $value
            ));
        }

        return $value;
    }

    /**
     * One font URL.
     *
     * THE SHAPE IS `Asset\AssetUrl`'S RULE, not a second copy of it. The option `brand` checks
     * its three addresses against exactly the same two shapes and the same character set, and
     * both values end up somewhere a browser fetches — so one rule, one place. What stays here is
     * the one condition that is only true for a font.
     *
     * THE EXTENSION IS CHECKED ON THE PATH, NOT ON THE WHOLE STRING, so a cache-busting query
     * (`…/inter.woff2?v=2`) still passes — that is how a project versions an asset.
     *
     * @param mixed $value
     */
    private static function url(string $where, $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('The key "url" of %s is required and must be a non-empty string, for example "/fonts/inter.woff2".', $where));
        }

        $value = AssetUrl::check(sprintf('The key "url" of %s', $where), trim($value));

        $path = explode('?', $value, 2)[0];
        $path = explode('#', $path, 2)[0];

        if (!str_ends_with(strtolower($path), '.woff2')) {
            throw new \InvalidArgumentException(sprintf(
                'The key "url" of %s carries "%s". The admin delivers WOFF2 and nothing else, so the path has to end in ".woff2".',
                $where,
                $value
            ));
        }

        return $value;
    }

    /**
     * One weight, or the range of a variable font.
     *
     * THE NUMBERS ARE READ, NOT JUST COUNTED. CSS defines `font-weight` as 1–1000, and a range
     * is written low-to-high; `9999` and `900 100` both pass a digit pattern and are both
     * refused by the browser, which drops the whole `@font-face` rule and leaves a project with
     * a font that silently does not arrive. Refusing them here makes that a failure at startup
     * with the entry named in it.
     *
     * @param mixed $value
     */
    private static function weight(string $where, $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        $value = is_string($value) ? trim($value) : '';

        if (preg_match(self::WEIGHT_PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'The key "weight" of %s must be a weight like "400", or the range of a variable font like "100 900".',
                $where
            ));
        }

        $numbers = array_map('intval', explode(' ', $value));

        foreach ($numbers as $number) {
            if ($number < self::WEIGHT_MIN || $number > self::WEIGHT_MAX) {
                throw new \InvalidArgumentException(sprintf(
                    'The key "weight" of %s carries "%s". CSS defines font weights from %d to %d; a value outside that makes the browser drop the whole @font-face rule.',
                    $where,
                    $value,
                    self::WEIGHT_MIN,
                    self::WEIGHT_MAX
                ));
            }
        }

        if (count($numbers) === 2 && $numbers[0] > $numbers[1]) {
            throw new \InvalidArgumentException(sprintf(
                'The key "weight" of %s carries "%s". A range is written from the lowest weight to the highest, for example "100 900".',
                $where,
                $value
            ));
        }

        return $value;
    }

    /** @param mixed $value */
    private static function style(string $where, $value): string
    {
        if (!is_string($value) || !in_array(trim($value), array('normal', 'italic'), true)) {
            throw new \InvalidArgumentException(sprintf('The key "style" of %s must be "normal" or "italic".', $where));
        }

        return trim($value);
    }
}
