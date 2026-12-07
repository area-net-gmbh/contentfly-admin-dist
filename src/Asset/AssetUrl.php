<?php

declare(strict_types=1);

namespace Areanet\ContentflyAdmin\Asset;

/**
 * One URL a project configures, checked where the project looks at it.
 *
 * WHY IT IS ITS OWN CLASS. Two options hand the admin an address of the project's own choosing —
 * `brand` (logo, its dark-surface version, favicon) and `fonts` (one WOFF2 per entry) — and both
 * put that address somewhere a browser will fetch: an attribute in the one case, a `url()` in
 * CSS in the other. The check is the same, and it was written twice before this class existed
 * (017-001-0003): a change to one copy would silently have left the other where it was.
 *
 * THE SCHEME IS THE WHOLE POINT. Escaping does not save an address — Twig escapes the characters
 * of `javascript:alert(1)` to exactly nothing, because there is nothing in it to escape. So only
 * two shapes pass: a root-relative path (`/img/logo.svg`) or an absolute `http`/`https` URL. A
 * protocol-relative `//host/…` is refused with them, because it reads like a path and behaves
 * like a foreign host.
 *
 * THE CHARACTER SET IS NARROWED ON TOP OF THAT, in the stance the other option checks take: a
 * quote, an angle bracket, a bracket or whitespace in a configured URL is a mistake worth a loud
 * failure, even where the way out would be escaped anyway. The bracket is in that list for the
 * CSS caller — inside `url('…')` it is what could end the function call.
 *
 * AND THAT BRACKET NARROWS `brand` TOO, deliberately: before this class, `/img/logo(1).svg` was
 * an accepted logo address and is now refused. One rule for both options is worth more than that
 * address — a parenthesis in an asset path is rare, the refusal happens while the manager is
 * being constructed and names the key, and a second rule that differed in one character is
 * exactly the thing a later change gets wrong.
 *
 * `$where` IS THE CALLER'S OWN WORDING, because the two options name their parts differently —
 * „the key "logo" of the option "brand"" against „the key "url" of entry #2 of the option
 * "fonts"". The message a project reads has to point at the place it typed, so the label comes
 * from the caller and only the rule lives here.
 */
final class AssetUrl
{
    /** Whitespace and every character that could leave an attribute or a CSS string. */
    private const FORBIDDEN_PATTERN = '#[\s"\'<>\\\\()]#';

    /** A root-relative path, or an absolute http(s) URL with a host and a path. */
    private const SHAPE_PATTERN = '#^(?:https?://[^/]+/|/(?!/))#';

    /**
     * @param string $where how the caller names the place this value came from
     *
     * @throws \InvalidArgumentException when the value could not be used as an address
     */
    public static function check(string $where, string $value): string
    {
        if (preg_match(self::FORBIDDEN_PATTERN, $value) === 1) {
            throw new \InvalidArgumentException(sprintf(
                '%s carries "%s", which contains whitespace, a quoting character or a bracket — a URL has none of these, and each of them could leave the attribute or the CSS string it travels into.',
                $where,
                $value
            ));
        }

        if (preg_match(self::SHAPE_PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                '%s carries "%s". Expected a path beginning with "/" or an absolute http(s) URL — nothing else may travel into the page.',
                $where,
                $value
            ));
        }

        return $value;
    }
}
