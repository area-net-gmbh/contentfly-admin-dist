<?php

declare(strict_types=1);

namespace Areanet\ContentflyAdmin\View;

use Symfony\Component\HttpFoundation\Request;

/**
 * The one place that says a save went through.
 *
 * WHY A QUERY PARAMETER AND NOT A FLASH BAG. A successful save answers `303` and the browser
 * then fetches the record's own page (`FormController::save()`). Whatever the message is, it
 * has to survive exactly that one redirect and nothing more — a flash bag would outlive it and
 * reappear on the next navigation the editor did not connect to any save. The parameter is also
 * what `ListController::report()` already does for bulk actions, so a reader finds one mechanic
 * in this package rather than two.
 *
 * WHY THE WORDING LIVES HERE AND NOT IN THE TEMPLATES. The same save can land on two different
 * pages: the record's form, or — when the core answers success without an id — the list. Both
 * must say the same thing, so neither template may own the sentence.
 *
 * THE MESSAGE IS DELIBERATELY NOT A TOAST. `#admin-notice` is reserved for the expired session
 * (`AdminManager`), and a notification system was ruled out in 016-003-0003. This renders as an
 * ordinary `.admin-message--success` in the page flow, where `aria`-wise it is a `status`.
 */
final class SaveReport
{
    public const PARAMETER = 'saved';

    public const CREATED = 'created';
    public const UPDATED = 'updated';

    /**
     * The sentences. Created and updated are kept apart on purpose: after an insert the editor
     * is looking at a record that did not exist a moment ago, and "Gespeichert" would not tell
     * them whether they just made a second one.
     *
     * @var array<string, string>
     */
    private const SENTENCES = array(
        self::CREATED => 'Der Datensatz wurde angelegt.',
        self::UPDATED => 'Die Änderungen wurden gespeichert.',
    );

    /**
     * The report for this request, or null when the URL carries none.
     *
     * Shaped like `ListController::report()` — `ok` plus `text` — so both feed the same
     * template block and a reader does not have to learn a second contract.
     *
     * @return array{ok: bool, text: string}|null
     */
    public static function from(Request $request): ?array
    {
        $saved = $request->query->get(self::PARAMETER);

        if (!is_string($saved) || !isset(self::SENTENCES[$saved])) {
            return null;
        }

        return array('ok' => true, 'text' => self::SENTENCES[$saved]);
    }

    /**
     * `?saved=<kind>` appended to a location, keeping an existing query string intact.
     */
    public static function appendTo(string $location, string $kind): string
    {
        $separator = strpos($location, '?') === false ? '?' : '&';

        return $location.$separator.self::PARAMETER.'='.rawurlencode($kind);
    }
}
