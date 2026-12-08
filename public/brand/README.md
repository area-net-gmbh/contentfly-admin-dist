# The admin's own brand assets

The mark and the typefaces an installation shows when it configures nothing. Until 1.3.0 the
options `brand` and `fonts` defaulted to empty and every installation showed no mark and the
system stack; since 1.4.0 the package brings its own, because the package is shipped by
AREA-NET and an unconfigured installation is meant to look finished rather than unbranded.

**A project replaces any of this without touching these files** — `brand` per key, `fonts` as a
whole list. `AdminManager::BRAND_FILES` and `AdminManager::FONT_FILES` name what is here;
`getBrand()` and `getFonts()` resolve the addresses. The way back to no mark at all is
`'brand' => ['logo' => '', 'logoInverse' => '', 'favicon' => '']` and `'fonts' => []`.

## The mark

| File | What it is | Modified from the original |
|---|---|---|
| `logo-area-net-dunkel.svg` | wordmark, dark lettering — for **light** surfaces (the sign-in mask) | nothing |
| `logo-area-net-weiss.svg` | wordmark, white lettering — for **dark** surfaces (the sidebar) | `preserveAspectRatio="none"`, `overflow="visible"` and the inline `style` removed |
| `favicon-area-net.svg` | the three red angles without the wordmark, square | centred in a 70-unit viewBox |
| `favicon-area-net.png` | 64×64 with alpha, the fallback for Safari | rendered from the SVG |

The wordmark is AREA-NET's own; each SVG carries its origin in a comment of its own. Only the
SVG favicon is the default — the layout prints exactly one `<link rel="icon">`, so a project
that wants the PNG points `brand.favicon` at it.

**Two reds exist and one of them governs.** The mark draws `#c61932`, the corporate palette
`#c50a33`, and the palette is the binding one — which is why the token layer of `admin.css` uses
it. The SVG files are **not** recoloured to match: on any surface only the mark appears, never
the two reds side by side.

## The typefaces

| File | Family | Cut | Read by |
|---|---|---|---|
| `inter-v20-latin-variable.woff2` | [Inter](https://github.com/rsms/inter) | variable, 100–900, latin subset | `--admin-font` |
| `plus-jakarta-sans-v12-latin-600.woff2` | [Plus Jakarta Sans](https://github.com/tokotype/PlusJakartaSans) | 600 only, latin subset | `--admin-font-display` |

Both are **SIL Open Font License 1.1**, and the verbatim licence text of each sits beside it:
`inter-OFL.txt` and `plus-jakarta-sans-OFL.txt`, downloaded from the projects' own repositories
and committed unmodified. The OFL requires the licence to travel with the font, so neither file
may be dropped from the package.

Only the cuts the admin actually uses are here. Inter is a variable font and covers every weight
in one file. Plus Jakarta Sans is read by three rules — `h1`, `.login__title` and
`.admin-picker__title` — and all three ask for `--admin-weight-bold`, so the single 600 cut is
the whole need; a second cut would be bytes on every page load for a weight no rule names.

**The third of those rules had to be told.** `.admin-picker__title` is an `h2` and the stylesheet
carries no `h2` rule, so it used to inherit the browser's own 700. With a system font that is a
real cut and costs nothing; with only a 600 file shipped, the browser synthesises the bold and it
reads visibly differently next to the other two. `admin.css` therefore declares the weight on
that rule — the alternative, shipping a 700 cut, is 12 KB per page load for a weight no rule
names.

**The system stack stays behind both families** in the token values. A project that drops the
files, or sets `'fonts' => []`, gets a readable interface in a different typeface rather than a
broken one.

## Neither the licence texts nor this file are served

`Asset\MediaTypes` knows no `.md` and no `.txt`, so `Controller\AssetController` answers 404 for
them and `Command\PublishAssetsCommand` leaves them out of the static copy — the same treatment
`public/vendor/README.md` gets. They are here to travel with the package, not to be requested.
