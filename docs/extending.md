# Extending the admin

Four stages, in the order you will meet them. Each costs more than the one before, and the jump
from stage 1 to stage 2 is the jump from configuration to code.

Stage 3 provides exactly three things: a route plus a menu or button entry, layout plus
authentication plus permission check, and access to the data layer. Everything else is your
page's own business, and that is deliberate — the smaller the contract, the longer it holds.

Everything is registered in one place, `custom/app.php`, in the options of the `AdminManager`.
There is **no autodiscovery**: you name your classes, class by class. The admin does not scan a
directory, because registration has to be complete before the routes are mounted, and that is
the one moment this package promises not to touch the filesystem.

## Stage 1 — Shaping fields with attributes

No code, and it covers most of what a project needs: label, order, tabs, read-only, hiding a
field, declaring it mandatory. Put `#[Admin]` on the property; it is optional per property and
per argument. The arguments and what omitting them means are in
[the README](../README.md#shaping-the-fields).

Two additions to what the README says:

- **`rte: true`** turns a `textarea` into a rich-text editor. It is the one argument that selects
  an input element rather than describing the field, and a widget you register in stage 2 beats
  it.
- **`description: '…'`** puts one sentence under the field's label, saying what belongs in it.
  It is read out with the field, not as loose text beside it. Leave it off and nothing is
  rendered — an empty hint is a gap that looks like a fault.
- **A description for a field you cannot annotate** goes in the `ui` option under `hints`,
  keyed by field name: `'PIM\\Kategorie' => ['hints' => ['treeParent' => 'Leer lassen für die
  oberste Ebene.']]`. This is the only route for the core's own fields — `treeParent`,
  `sorting`, `isActive` and their siblings live in the core's model, where `#[Admin]` cannot
  reach. Where both are set, the `ui` option wins, like every other stage-3 setting.
- **For entities you cannot annotate** — the core's own `File`, `Group`, `Tag` and `Folder`, or
  anything from a third-party package — use the `ui` option instead. It carries the same
  shaping per entity, keyed by entity name, with `label`, `list`, `tabs` and `widgets`. Whether
  the names you use exist is checked against the schema on the first render, and the message
  names the unknown entity or field.

### Fields that come from the core

`Base` and `BaseTree` bring fields of their own, and `#[Admin]` cannot reach them — the model is
the core's, not yours. Those fields therefore carry a German default label instead of one derived
from the property name, which is where `Tree Parent` and `Sorting` used to come from in an
otherwise German form:

| Property | Label | Property | Label |
|---|---|---|---|
| `id` | ID | `isIntern` | Intern |
| `treeParent` | Übergeordnet | `created` | Erstellt |
| `treeChilds` | Untergeordnet | `modified` | Geändert |
| `sorting` | Reihenfolge | `user` | Bearbeiter |
| `isActive` | Aktiv | `userCreated` | Angelegt von |
| `users` | Benutzer | `groups` | Gruppen |
| `views` | Aufrufe | | |

These are defaults, not fixtures: a label you set — through `#[Admin(label: …)]` on your own
field or through the `ui` option for an entity you cannot annotate — is read first and wins. A
field of your own that happens to carry one of these names gets the default too, and overriding
it works the same way.

## The design contract — classes and tokens

Stages 2 and 3a ship markup, and that markup has to look like the rest of the admin. You get
there with the package's own classes and custom properties. **No stylesheet of your own, no build
step, no npm** — the two examples below use nothing but what is listed here.

What follows is the whole promise. It is short on purpose: the smaller the contract, the longer it
holds, exactly as with stage 3's five guarantees.

### Promised — use these freely

**The 64 custom properties** declared in `@layer tokens` of `admin.css`. The authoritative list is
`TOKENS` in `src/Asset/TokenStyle.php`, which is also the whitelist of the
[`tokens` option](../README.md#configuration-options). Read them with `var(--admin-…)`; set them through that
option, never in markup.

**Read the tokens, never their values.** Since 1.4.0 the layer carries the AREA-NET values: the
accent is `#c50a33`, not the `#E1001A` an older page of this guide may still show, and the
heading font is a face the package ships rather than the system stack. A project may replace all
of them — `presets/contentfly.php` restores the pre-1.4.0 set in one line. Markup that reads
`var(--admin-accent)` survives both; markup that hardcodes a colour does not.

**These 20 classes and one partial**, grouped by what you build with them:

| Purpose | Classes |
|---|---|
| Wrapper for your content inside `{% block content %}` | `admin__main` |
| Heading line with its actions | `admin-page-head`, `admin-page-head__actions` |
| A table that looks like the record list | `admin-list__surface`, `admin-list`, `admin-list__head`, `admin-list__row`, `admin-list__cell` |
| Buttons and links that act | `admin-button`, `admin-button--primary`, `admin-button--danger` |
| A message above the content | `admin-message` plus `admin-message--success`, `--problem` or `--notice` |
| A hint inside the content | `admin-notice` |
| A named empty state | `admin-empty`, `admin-empty__title`, `admin-empty__hint` |
| A form control in a widget | `admin-form__control`, and `{% include 'widget/_label.html.twig' %}` for the label |

### Internal — do not rely on these

**Everything else in `admin.css`**, and that is the larger part: 216 class names live there. In
particular the inner classes of the record list, the file manager, the tree and the picker
overlay, the `@layer` structure, and the shape of any selector. They changed repeatedly while the
views were built and they will change again.

The rule of thumb: a class is promised if it is in the table above. Not "if it exists", not "if it
looks stable", and not "if it worked once".

### Four things not to do

1. **Do not write a colour, a spacing or a radius into your markup.** No `style="…"`, no hex
   value. Everything visual comes from a class, and everything variable from a token — otherwise
   a project that recolours the admin finds your page unchanged in the middle of it.
2. **Do not invent a class inside the package's blocks.** Names starting `admin-` or `login` belong
   to the package. A name like `admin-form__slider` does nothing today and silently changes your
   markup the day the package defines it. Your own classes carry your own prefix.
3. **Do not copy `admin.css`.** A copy stops receiving fixes on the day you make it, and it
   doubles every token declaration, so the `tokens` option then reaches one of the two files.
4. **Do not override package internals.** If a promised class does not do what you need, that is
   worth reporting; a rule of your own aimed at `.admin-list__cell` is a bet on a name you were
   told not to bet on.

Needing something genuinely different is legitimate — a chart, a calendar, a map. Then write your
own class with your own prefix in your own stylesheet, and build it out of the tokens so it
recolours with everything else. That is one file in your project, not a change to the package.

## Stage 2 — Your own field widget

When an element itself has to be different: a colour picker, a map, a slider. Which type becomes
which element, and the full set of rules for replacing one, is
[docs/field-types.md](field-types.md). The three steps in short:

```php
// custom/app.php
$app['adminManager'] = new \Areanet\ContentflyAdmin\AdminManager($app, [
    'widgetRoot' => __DIR__ . '/widgets',
    'widgets'    => static function (\Areanet\ContentflyAdmin\View\WidgetRegistry $registry): void {
        $registry->registerField('Offer', 'colour', 'custom-colour-picker');
        // or for every field of a type:
        // $registry->registerType('decimal', 'custom-slider');
    },
]);
```

Your key must carry the prefix `custom-`. The fragment then goes to
`<widgetRoot>/custom-colour-picker.html.twig`, where the admin finds it as
`@project/custom-colour-picker.html.twig`:

```twig
{# custom/widgets/custom-colour-picker.html.twig #}
{% include 'widget/_label.html.twig' %}

<input class="admin-form__control"
       type="color"
       id="field-{{ field.property }}"
       name="{{ field.property }}"
       value="{{ field.value is empty ? '#000000' : field.value }}"
       data-controller="custom-colour-picker"
       {%- if field.required %} required{% endif %}
       {%- if field.error %} aria-invalid="true" aria-describedby="{{ described }}"{% endif %}>
```

That is the complete widget, and it needs no CSS of its own. Two of the promised names do the
work:

- **`admin-form__control`** gives your element the border, radius, height and focus ring of every
  other field. Leave it off and the field sits in the form looking like nothing else in it. Put it
  on whatever the editor actually operates — the `input`, `select` or `textarea`, not a wrapper.
- **`widget/_label.html.twig`** beats rebuilding the label: `widget/…` stays Twig's main
  namespace, so your fragment can pull in the package's parts, and you get the required marker
  with it. Omitting it means omitting the `for`/`id` pairing too.
- **A widget with *several* controls includes it as a group.** Pass `gruppe: true` and the label
  comes out as `<span id="field-<property>-label">` instead of a `<label for>`; put
  `role="group"` and `aria-labelledby="field-<property>-label"` on the element that holds the
  controls. A `<label for>` can only name one control, so on a set of checkboxes or radios it
  names nothing — a screen reader then reads the label as loose text beside the field. The
  package's own `checkboxgroup` and `radio` fragments are the worked example.

  ```twig
  {% include 'widget/_label.html.twig' with {gruppe: true} %}
  <div class="admin-form__checkboxes" role="group"
       aria-labelledby="field-{{ field.property }}-label">
  ```

The fragment receives `field` and `described` and nothing else — the key list is in
[docs/field-types.md](field-types.md).

Need an element the package has no class for — a slider's value read-out, a colour swatch grid?
Then wrap it in a class of **your own** prefix and style that in your own stylesheet, out of the
tokens. What you must not do is name it `admin-form__something`: see *Four things not to do*.

If it needs behaviour, add a Stimulus controller beside it, named after the key:

```js
// custom/widgets/controllers/custom-colour-picker_controller.js
import { Controller } from '@hotwired/stimulus'

export default class extends Controller {
    connect () { /* … */ }
}
```

## Stage 3a — Your own page

A screen that is not a table at all: a generator, an evaluation, an import.

```php
// custom/Admin/NewsletterPage.php
namespace Custom\Admin;

use Areanet\ContentflyAdmin\Attribute\AdminAction;
use Areanet\ContentflyAdmin\Attribute\AdminPage;
use Areanet\ContentflyAdmin\Page\AbstractAdminPage;
use Symfony\Component\HttpFoundation\Response;

#[AdminPage(
    route:      '/newsletter',
    label:      'Newsletter',
    group:      'Tools',
    permission: 'Offer:read',
)]
final class NewsletterPage extends AbstractAdminPage
{
    public function index(): Response
    {
        $result = $this->api->getList('Offer');
        $rows   = is_array($result) ? ($result['objects'] ?? []) : [];

        return $this->render('@project/admin/newsletter.html.twig', [
            'rows' => $rows,
            'sent' => $this->request->query->get('sent') === '1',
        ]);
    }

    #[AdminAction(method: 'POST', route: '/newsletter/send')]
    public function send(): Response
    {
        // … do the work …

        return new Response('', 303, ['Location' => '/admin/newsletter/?sent=1']);
    }
}
```

```php
// custom/app.php
'pages' => static function (\Areanet\ContentflyAdmin\Page\PageRegistry $registry): void {
    $registry->register(\Custom\Admin\NewsletterPage::class);
},
```

And the other half, the template. It extends the admin layout and fills one block; everything
visible comes from the promised classes, so it needs no stylesheet of its own:

```twig
{# custom/widgets/admin/newsletter.html.twig #}
{% extends "layout.html.twig" %}

{% block content %}
<main class="admin__main">
    <div class="admin-page-head">
        <h1>Newsletter</h1>
        <p class="admin-page-head__actions">
            <button type="submit" form="newsletter-send"
                    class="admin-button admin-button--primary">Send now</button>
        </p>
    </div>

{% if sent %}
    <p class="admin-message admin-message--success" role="status">The newsletter has been sent.</p>
{% endif %}

{% if rows is empty %}
    <div class="admin-list__surface">
        <div class="admin-empty">
            <p class="admin-empty__title">No offers to announce.</p>
            <p class="admin-empty__hint">Create an offer first; it will appear here.</p>
        </div>
    </div>
{% else %}
    <div class="admin-list__surface">
        <table class="admin-list">
            <thead>
                <tr>
                    <th scope="col" class="admin-list__head">Title</th>
                    <th scope="col" class="admin-list__head">Valid until</th>
                </tr>
            </thead>
            <tbody>
            {% for row in rows %}
                <tr class="admin-list__row">
                    <td class="admin-list__cell">{{ row.title }}</td>
                    <td class="admin-list__cell">{{ row.validUntil }}</td>
                </tr>
            {% endfor %}
            </tbody>
        </table>
    </div>
{% endif %}

    <form id="newsletter-send" method="post" action="{{ homeUrl }}newsletter/send">
        <input type="hidden" name="{{ csrfField }}" value="{{ csrfToken }}">
    </form>
</main>
{% endblock %}
```

Six things that example is showing on purpose:

- **`<h1>` carries no class.** `.admin-page-head > h1` styles it from the frame, and the frame is
  also what puts the main action on the same line, pushed right by `admin-page-head__actions`.
- **`admin__main` is a width brake, not the sheet.** It carries `min-width: 0` and nothing else —
  that is what keeps a wide table from pushing the whole column sideways. The padding and the
  frame around your content come from the shell above it, so a page that fills
  `{% block content %}` without this wrapper still sits in the right place; it just loses the
  brake.
- **The table sits inside `admin-list__surface`.** That wrapper is what makes it a white sheet
  that scrolls sideways on a narrow screen instead of stretching the page. The `table` alone
  looks almost right and overflows.
- **An empty result gets `admin-empty`, not an empty table** — inside the same
  `admin-list__surface`. A table with a head and no rows tells the editor nothing. And
  `admin-empty` carries only its padding and centring on purpose: the white sheet is the
  wrapper's job, so an empty state without one is centred text on the bare work surface.
- **The submit button lives in the heading line, its form at the bottom.** `form="…"` on the
  button is how a button acts on a form it does not sit inside — HTML allows no nested forms, and
  the admin's own list does the same thing.
- **The form's address is built from `homeUrl`, not written out.** `homeUrl` is the admin's
  prefix with a trailing slash, so `{{ homeUrl }}newsletter/send` is correct in a project that
  mounted the admin somewhere other than `/admin`. Writing the prefix into the template is the
  one way to make a page that only works in your own installation. In PHP there is no such
  variable, so the `Location` of a redirect does carry the prefix — change it when you change
  `prefix`.

What the base class hands you: `$this->request` (the Symfony request), `$this->api` (the data
layer), `render()` for a page inside the admin layout, and `write()` for one write against the
core. `handle()` is final — it is the dispatcher's entry, not yours.

Six things that are easy to get wrong:

- **`route` is relative to the admin's prefix** and has a leading slash: `/newsletter` answers
  at `/<prefix>/newsletter`.
- **A page answers at exactly one spelling, and it is the one *with* a trailing slash**:
  `/<prefix>/newsletter/`. Without it the address matches no route at all. This is not a choice
  the admin makes — the router underneath matches the path literally, and a page is mounted
  under an empty route name, which is what puts the slash there. The same rule explains why
  `/<prefix>/files/` wants the slash and `/<prefix>/login` does not. Link to a page the way the
  menu does and you always get the right form; a hand-typed or copied address may not.
  Tolerating both spellings belongs to the core and is tracked there, not here.
- **No placeholders in a route.** The dispatcher looks an address up rather than matching a
  pattern, so parameters travel in the query string. No dot either.
- **`index()` is required.** Any other method that should be reachable needs `#[AdminAction]`;
  without it the page refuses the call and says so.
- **The template lives under `widgetRoot`**, which is the same option as in stage 2 — the
  `@project` namespace points there. A page template therefore needs `widgetRoot` set even if
  you ship no widget at all.
- **The template extends the admin layout** and fills one block:
  `{% extends "layout.html.twig" %}` then `{% block content %}…{% endblock %}`. `title`,
  `stylesheet`, `importmap`, `tokenStyle`, `fontFaces`, `menu`, `logoutUrl`, `homeUrl`,
  `breadcrumb` and `brand` are already set for you — `tokenStyle`, `homeUrl`, `breadcrumb` and `brand` since
  story 016-002, which gave the admin its sidebar, its top bar and the `tokens` option. `brand`
  carries three keys: `logo` (light surfaces — the sign-in mask and, on a light plate, the
  sidebar), `logoInverse` (the version drawn for a dark surface; the sidebar then drops the plate,
  and the sign-in mask never reads it) and `favicon`. **Since 1.4.0 each key falls back to the
  package's own mark**, not to an empty string — a key is empty only where the project set it to
  `''` on purpose. `tokenStyle` is why your own page is recoloured along with the rest, and
  `fontFaces` is why it is set in whatever typeface applies — the package's two faces by default,
  the project's where it names its own. The layout prints both, so extending the layout is all
  you do. `breadcrumb` arrives filled with your page's own label, so the path above
  the work surface names your page without you doing anything.
- **A POST carries the form token.** You do not have to know the mechanism — render the hidden
  field as the template above does and you are done. Write `{{ csrfField }}` rather than the name
  it resolves to: a hand-written one has been wrong before. Only POST is checked; a GET action is
  a second view of the page and changes nothing.

`permission` is optional and takes the form `<Entity>:<read|write|delete>`. The order is
permission first, then token: who the editor is does not depend on which form they arrived from.

## Stage 3b — Your own action on an existing entity

No new menu entry, but a button on a record — or a bulk action in the list. This is a different
base class from stage 3a:

```php
// custom/Admin/WordExportAction.php
namespace Custom\Admin;

use Areanet\ContentflyAdmin\Attribute\AdminRowAction;
use Areanet\ContentflyAdmin\Page\AbstractRowAction;
use Symfony\Component\HttpFoundation\Response;

#[AdminRowAction(
    entity:     'Offer',
    label:      'Export as Word',
    icon:       'download',
    bulk:       true,          // additionally a bulk action in the list
    permission: 'Offer:read',
)]
final class WordExportAction extends AbstractRowAction
{
    public function __invoke(array $ids): Response
    {
        // one .docx for a single id, a zip for several
    }
}
```

```php
// custom/app.php
'rowActions' => static function (\Areanet\ContentflyAdmin\Page\RowActionRegistry $registry): void {
    $registry->register(\Custom\Admin\WordExportAction::class);
},
```

`$this->request` and `$this->api` are available as in stage 3a; there is no `render()`, because an
action answers with whatever it produces.

Seven rules, each with its reason:

1. **`__invoke(array $ids)` is the only method you write.** No constructor, no guard clauses, no
   token comparison, no unpacking of `ids[]` — all of that is in the package. In the action, every
   action would have its own version and one of them would be wrong.
2. **One piece of code for one id and for many.** The row button and the bulk button call the same
   method. Where the difference matters it is a `count($ids)`: a `.docx` for one, a zip for
   several. Two methods would be two places that drift apart.
3. **The ids are strings, not numbers.** Record ids are UUIDs. An `(int)` cast turns every one of
   them into `0` and sets the action loose on a record that does not exist. They arrive without
   duplicates, without empty values, and never as an empty array.
4. **A row button acts on its row only**, even when something further up the list is ticked.
   Selections and row buttons sit in the same form — HTML allows no second one inside it — and a
   button submits the selection by itself. The dispatcher therefore does not read `ids[]` at all
   once a row id is present.
5. **Your `Response` arrives unchanged.** No layout, no post-processing, no rewritten headers: set
   `Content-Type` and `Content-Disposition` yourself. A return value that is not a `Response`
   cannot even be loaded — the base class's return type rejects it at class load, not at click.
6. **`permission` is `<Entity>:<read|write|delete>`**, the same format and the same parser as a
   page. Without it, the action is there for anyone who may read the entity — and that right is
   checked in any case, because without it there is no list to act from. Whoever lacks it neither
   sees the button **nor** reaches it by its address.
7. **The address comes from the class name**, not from a sixth attribute argument:
   `WordExportAction` becomes `word-export` — the short name, hyphenated at its humps, lower case,
   with a trailing `Action` removed because every one of these classes ends in it. Nobody types
   that address; it is the target of a form button. Two classes of one entity with the same short
   name are refused loudly at registration.

## The two action surfaces

They are easy to confuse, and they are not alternatives:

| | `#[AdminRowAction]` | `#[AdminAction]` |
|---|---|---|
| What it is | A whole action class on an entity | A method marker inside a page or row action |
| Applies to | A class extending `AbstractRowAction` | One method of a stage-3a or 3b class |
| Appears as | Button on a record, optionally a bulk action | Nothing by itself — you link or post to it |
| Own permission | Optional, via its `permission` argument | None of its own; it inherits the class's |

An `#[AdminAction(method: 'POST')]` route verifies the form token, like every other submit path
of the admin. It carries no permission argument on purpose: the class it sits in already declares
who may be there.

## What the contract does not provide

Stage 3 gives you a route, a layout, authentication, a permission check and the data layer.
Everything else is yours: no form builder, no validation framework, no state machine. If your
page needs one, it brings its own — which is why the contract has stayed small enough to keep.

For a record action in particular, note what you do **not** have to build: no route, no mount, no
controller, no importmap entry, no JavaScript and no CSS. The buttons attach themselves to the
list's existing multi-select.

One thing that is less than it sounds: `icon` is a **hook, not an image**. The package ships no
icon set; it emits `data-icon` plus a modifier class, and the picture comes from your own
stylesheet. The label is always written out either way, so an action without a matching icon rule
is still perfectly usable.
