<?php

declare(strict_types=1);

namespace Areanet\ContentflyAdmin\Controller;

use Areanet\ContentflyAdmin\AdminManager;
use Areanet\ContentflyAdmin\Asset\FontFaces;
use Areanet\ContentflyAdmin\Asset\TokenStyle;
use Areanet\ContentflyAdmin\Asset\Importmap;
use Areanet\ContentflyAdmin\Auth\FormToken;
use Areanet\ContentflyAdmin\Schema\Envelope;
use Areanet\ContentflyAdmin\View\FieldError;
use Areanet\ContentflyAdmin\View\MenuBuilder;
use Areanet\ContentflyAdmin\View\TemplateRenderer;
use Areanet\PIM\Classes\Api;
use Areanet\PIM\Classes\Exceptions\ContentflyException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The file manager: folders, files, preview, and the three write paths.
 *
 * ITS OWN MOUNT UNDER `/<prefix>/files`, and it has to be one — `RouteManager` keys its
 * providers by mount path, so a second `mount($prefix, …)` would replace `AdminController`
 * instead of extending it. That the address is a function area of its own rather than
 * `/<prefix>/PIM-File` is ADR 0012, applied here by ADR 0020.
 *
 * IT IS NOT A SCHEMA-DRIVEN VIEW, and that is what makes it different from the four entry
 * points before it. The list, the form, the options search and the bulk actions all take an
 * entity from the URL and work out everything else from the schema. This one addresses two
 * fixed entities — `PIM\File` and `PIM\Folder` — because a file manager is a function, not a
 * table. The entity names are therefore constants here instead of a route placeholder.
 *
 * THE FOLDER TRAVELS IN THE QUERY STRING, never as a path segment. A placeholder in this core
 * matches a single segment and nothing reachable from a package can widen it (ADR 0007), so no
 * route could address a folder tree of arbitrary depth. The list keeps its own state in the
 * query string for the same reason (ADR 0018). ADR 0020 records the decision.
 *
 * BOTH GUARDS ARE HERE BECAUSE IT IS THE FIFTH ENTRY POINT. `GuardsPermissions` says it plainly:
 * whoever adds one adds both checks or neither. The whitelist answers 404 for an entity the
 * project did not release, the permission answers 403 as a page — and both run before the core
 * is asked anything.
 */
final class FileController
{
    use CallsCore;
    use GuardsCoreVersion;
    use GuardsPermissions;
    use ResolvesFiles;

    /**
     * The entity whose records this view manages.
     *
     * A CONSTANT AND NOT A ROUTE PLACEHOLDER. The file manager is built around the fields of
     * `PIM\File` — folder, preview, name — and would not work against any other entity, so
     * taking the name from the URL would offer a freedom that does not exist. It is still
     * checked against the project's whitelist below, because a project that does not release
     * `PIM\File` does not get a file manager either (ADR 0005).
     */
    public const ENTITY_FILE = 'PIM\\File';

    /** The tree entity that gives the files their folders. */
    public const ENTITY_FOLDER = 'PIM\\Folder';

    /** How many files one page of the listing shows. */
    public const ITEMS_PER_PAGE = 50;

    /** The form field that names the action a POST asks for. */
    public const ACTION_FIELD = 'action';

    /**
     * The write actions this view offers.
     *
     * FOLDERS JOINED THE LIST WITH 000-002-0016. Until then this said "files only — folders are
     * navigation (ADR 0020)", which read like a prohibition and was none: ADR 0020 decides how a
     * folder is *addressed* (a query parameter, not a path segment), not whether it can be
     * managed. The pilot needed to create one and had no way to.
     */
    public const RENAME = 'rename';
    public const MOVE   = 'move';
    public const DELETE = 'delete';

    /** Creating, renaming and deleting a folder (000-002-0016, ADR 0048). */
    public const FOLDER_CREATE = 'folder-create';
    public const FOLDER_RENAME = 'folder-rename';
    public const FOLDER_DELETE = 'folder-delete';

    /** Das Feld, mit dem eine Baum-Entitaet ihren uebergeordneten Eintrag nennt. */
    public const TREE_PARENT = 'treeParent';

    /** What the delete does with the files in the folder — the two answers of ADR 0048. */
    public const FOLDER_FILES_MOVE   = 'verschieben';
    public const FOLDER_FILES_DELETE = 'loeschen';

    /**
     * Uploading one file.
     *
     * ONE FILE PER REQUEST, not a batch (ADR 0021). A batch POST that exceeds `post_max_size`
     * arrives with an empty `$_POST` — the token field included —, so a size problem would be
     * reported as an expired form and the editor would look in the wrong place. A per-file
     * progress bar is not derivable from a batch either: `upload.onprogress` only knows the
     * total.
     */
    public const UPLOAD = 'upload';

    /**
     * The action the metadata form on a file's own page submits (003-003-0004).
     *
     * ITS OWN ACTION AND NOT A FOURTH BRANCH OF `write()`. The three write paths of the listing
     * all return to a folder; this one returns to the file's page and keeps the editor's input
     * when the core refuses, which a 303 cannot do.
     */
    public const METADATA = 'metadata';

    /**
     * The three fields the metadata form writes, and nothing else.
     *
     * `description` IS LEFT OUT ON PURPOSE (ADR 0022). It exists on `PIM\File`, story 003-003
     * does not ask for it, and a field nobody asked for is one more thing to keep.
     */
    public const METADATA_FIELDS = array('alias', 'title', 'altText');

    /**
     * The column length all three share.
     *
     * MEASURED IN THE RUNNING DATABASE, not assumed: `pim_file.alias`, `.title` and `.altText`
     * are each `varchar(255) NULL`. The 20 characters of `ThumbnailSetting.alias` are a
     * different column of a different table — that one names a derivative size, this one is the
     * file's own short name.
     *
     * CHECKED HERE RATHER THAN LEFT TO THE DATABASE. The harness runs with
     * `STRICT_TRANS_TABLES`, so an over-long value is an error and not a silent truncation — but
     * it surfaces as an unreadable 500, and a sentence at the field is the better answer than
     * that.
     */
    public const METADATA_MAX_LENGTH = 255;

    /**
     * The field that asks for a machine-readable answer instead of the redirect.
     *
     * AN EXPLICIT FIELD AND NOT `Accept` (ADR 0021). The uploading controller builds its own
     * `FormData`, so it can state what it wants; a header would leave the answer's shape to a
     * browser default, and the gate would have to forge headers to test either branch.
     */
    public const FORMAT_FIELD = '_format';

    /** The one value `FORMAT_FIELD` understands. Anything else is the ordinary redirect. */
    public const FORMAT_JSON = 'json';

    /**
     * The parameter names the report owns.
     *
     * Stripped out of a carried folder address so a stale copy cannot describe an action that did
     * not happen in this request — the same rule `BulkController` follows.
     *
     * @var list<string>
     */
    public const REPORT_KEYS = array('done', 'code');

    /** What a cell shows when the value is null or empty — never an empty-looking table. */
    private const EMPTY_CELL = '—';

    /**
     * The core's upload route, and the field it reads the file from.
     *
     * Fixed for the same reason as `CORE_FILE_ROUTE`: `file` is a prefix the core mounts itself.
     * The field name is the core's too — `uploadAction` asks `$request->files->get('file')`
     * (`Controller/FileController.php:100`), so the form's input has to be called that and
     * nothing else.
     */
    private const CORE_UPLOAD_ROUTE = '/file/upload';
    private const CORE_UPLOAD_FIELD = 'file';

    /** @var \Areanet\PIM\Classes\Kernel\ApplicationInterface */
    private $app;

    public function __construct($app)
    {
        $this->app = $app;
    }

    /**
     * The file manager's page.
     *
     * The route is registered `isSecure = true`: reading files goes through `Api::getList()`,
     * which asks `Permission::isReadable()` about `auth.user`, and only a guarded main request
     * sets it.
     *
     * THE THREE GATES RUN IN THIS ORDER, the same order all four earlier entry points use:
     * core version, whitelist, permission. The version guard comes first because a mismatched
     * core makes every answer below it meaningless; the whitelist comes before the permission
     * because "not released" and "not allowed" are different statements and the whitelist is
     * the outer one (ADR 0005).
     */
    public function filesAction(Request $request): Response
    {
        if (($refusal = $this->guard()) !== null) {
            return $refusal;
        }

        $manager = $this->app[AdminManager::CONTAINER_KEY];

        if (!in_array(self::ENTITY_FILE, $manager->getEntities(), true)) {
            return new Response('', 404);
        }

        if (!$this->mayRead(self::ENTITY_FILE)) {
            return $this->accessDeniedPage(self::ENTITY_FILE);
        }

        /*
         * A POST IS AN ACTION, A GET IS THE PAGE. The mount is `match()` for exactly this reason:
         * a `post()` written beside a `get()` on the same path would have replaced it instead of
         * adding to it, so the method is decided here rather than by the router.
         *
         * A GET is never an error on this route — someone reloading after an action or typing the
         * address wants the listing, which is what follows.
         */
        if ($request->isMethod('POST')) {
            return $this->write($request, $manager->getPrefix().'/files/');
        }

        $api = new Api($this->app, $request);

        /*
         * THE TREE IS ASKED FOR ONLY WHEN IT MAY BE READ, and that is not a nicety —
         * `Api::getTree2()` raises a `ContentflyException` for a folder entity the editor may not
         * read (`Api.php:2430`). Asking first and leaving the column out is the additive masking
         * ADR 0019 settled on for the form: a missing right takes something away, it never turns
         * the whole page into a refusal. The files themselves are a different entity and stay
         * listed.
         */
        $mayReadFolders = $this->mayRead(self::ENTITY_FOLDER);
        $tree           = $mayReadFolders ? $api->getTree2(self::ENTITY_FOLDER) : null;

        $folder = self::requestedFolder($request, $tree, $mayReadFolders);
        $page   = self::page($request);

        /*
         * `getList()` ANSWERS `null` FOR AN EMPTY RESULT, not an empty list, and
         * `ListController` normalises the same special case away at the same edge.
         */
        $result = $api->getList(
            self::ENTITY_FILE,
            array(self::PARAM_FOLDER => $folder ?? self::FOLDER_UNSET),
            array('name' => 'ASC'),
            null,
            array('id', 'name', 'type', 'size', 'width', 'height', 'folder'),
            null,
            false,
            $page,
            self::ITEMS_PER_PAGE
        );

        $records = is_array($result) ? ($result['objects'] ?? array()) : array();
        $total   = is_array($result) ? (int) ($result['totalObjects'] ?? 0) : 0;

        /* Clamped the way the core clamps it, so the pager and the address cannot disagree. */
        $pages = max(1, (int) ceil($total / self::ITEMS_PER_PAGE));
        $page  = min($page, $pages);

        $base = $manager->getPrefix().'/files/';

        $files = self::rows($records, $manager->getThumbnailAlias(), $base);

        /* Der Knoten des geoeffneten Ordners — fuer Umbenennen und die Loesch-Rueckfrage. */
        $pfad       = $folder === null || !is_array($tree) ? array() : self::pathTo($tree, $folder);
        $folderNode = $pfad === array() ? null : $pfad[count($pfad) - 1];

        /*
         * THE FALLBACK IS THE BROWSER'S, AND IT HAS TO BE (Schema-Vertrag L25).
         *
         * Whether `thumbnailAlias` names an existing row cannot be found out from here. The rows
         * are `PIM\ThumbnailSetting`, the installer marks both of its defaults `isIntern`, and
         * `Api::getList()` hard-codes `isIntern = false` (`Api.php:1292`) — so the one read path
         * this package uses can never see them, whatever the editor's permissions. Measured, not
         * assumed: a list call for `pim_list` comes back empty on an installation that has it.
         *
         * Reaching past `Api` into the entity manager would answer the question and would also be
         * the first place in this package to do it; "pure API consumer" is what the project is.
         * So the question is left where it is answerable: the derivative either arrives or it
         * does not, and the browser is what finds out. `admin/file-preview` swaps such an image
         * for the original — which also covers the cases a lookup would have missed, a row that
         * exists but cannot be applied to this particular file among them.
         */
        $controllers = array();

        foreach ($files as $file) {
            if ($file['preview'] !== null) {
                $controllers['admin-file-preview'] = 'admin/file-preview';
                break;
            }
        }

        /*
         * THE UPLOAD MODULE IS REGISTERED EXACTLY WHEN THE ZONE IS RENDERED, which is the write
         * permission and nothing else. Registering it for a read-only editor would load a module
         * whose element never exists.
         */
        if ($this->mayWrite(self::ENTITY_FILE)) {
            $controllers['admin-upload'] = 'admin/upload';
        }

        $token = FormToken::issue($request);

        $html = $this->app[TemplateRenderer::CONTAINER_KEY]->render('files.html.twig', array(
            'title'      => 'Dateien — '.$manager->getTitle(),
            'stylesheet' => $manager->assetUrl('admin.css'),
            'importmap'  => Importmap::scriptTag($manager),
            'tokenStyle' => TokenStyle::styleTag($manager->getTokens()),
            'fontFaces' => FontFaces::styleTag($manager->getFonts()),
            'menu'       => $this->app[MenuBuilder::CONTAINER_KEY]->build(),
            'logoutUrl'  => $manager->getPrefix().'/logout',
            'homeUrl'    => $manager->getPrefix().'/',
            'brand'      => $manager->getBrand(),
            /*
             * NUR „Dateien" IN DER KOPFLEISTE. Der Weg durch die Ordner steht als `trail` in
             * der Ansicht selbst, wo er zur Arbeit gehoert; ihn oben zu wiederholen waere
             * derselbe Pfad an zwei Stellen.
             */
            'breadcrumb' => array(array('label' => 'Dateien')),
            'tree'       => $tree === null ? null : self::treeLinks($tree, $base, $folder),
            'trail'      => $tree === null ? array() : self::trail($tree, $folder, $base),
            'rootUrl'    => $base,
            'isRoot'     => $folder === null,
            'files'       => $files,
            'controllers' => $controllers,
            'report'      => self::report($request),
            'token'       => $token,
            'tokenField'  => FormToken::FIELD,
            'actionField' => self::ACTION_FIELD,
            'actions'     => array(
                'rename' => self::RENAME,
                'move'   => self::MOVE,
                'delete' => self::DELETE,
                'upload' => self::UPLOAD,
                'folderCreate' => self::FOLDER_CREATE,
                'folderRename' => self::FOLDER_RENAME,
                'folderDelete' => self::FOLDER_DELETE,
            ),
            /*
             * WAS DIE ORDNERVERWALTUNG ZU WISSEN BRAUCHT (000-002-0016, ADR 0048). `fileCount`
             * ist die Zahl, die in der Rueckfrage vor dem Loeschen steht — sie kommt aus
             * derselben Abfrage wie die Liste, nicht aus einer zweiten.
             */
            'folderAdmin' => array(
                'mayWrite'    => $this->mayWrite(self::ENTITY_FOLDER),
                'mayDelete'   => $this->mayDelete(self::ENTITY_FOLDER),
                'title'       => $folderNode === null ? null : (string) ($folderNode['title'] ?? ''),
                'fileCount'   => $total,
                'hasChildren' => $folderNode !== null && ($folderNode['childs'] ?? array()) !== array(),
            ),
            'folderModes' => array(
                'move'   => self::FOLDER_FILES_MOVE,
                'delete' => self::FOLDER_FILES_DELETE,
            ),
            'folderField' => self::PARAM_FOLDER,
            /*
             * The file input has to carry the core's own field name, and the `accept` value is
             * whatever the project stated — empty means the template writes no attribute at all
             * (ADR 0021).
             */
            'uploadField'  => self::CORE_UPLOAD_FIELD,
            'uploadAccept' => $manager->getUploadAccept(),
            /*
             * The upload module adds this field to ask for the machine-readable answer. It is
             * deliberately **not** a hidden input: in the markup it would travel with the
             * no-JavaScript submit too, and that path needs the redirect.
             */
            'formatField' => self::FORMAT_FIELD,
            'formatJson'  => self::FORMAT_JSON,
            'mayWrite'    => $this->mayWrite(self::ENTITY_FILE),
            'mayDelete'   => $this->mayDelete(self::ENTITY_FILE),
            'moveTargets' => $tree === null ? null : self::moveTargets($tree),
            'folder'      => $folder,
            'pagination' => array(
                'page'    => $page,
                'pages'   => $pages,
                'total'   => $total,
                'prevUrl' => $page > 1 ? self::url($base, $folder, $page - 1) : null,
                'nextUrl' => $page < $pages ? self::url($base, $folder, $page + 1) : null,
            ),
        ));

        $response = new Response($html, 200, array('Content-Type' => 'text/html; charset=UTF-8'));

        /*
         * The token's cookie is set once per session, exactly as the list and the form view set
         * it: the row forms post back to this route, and without the cookie `FormToken::verify()`
         * would have nothing to compare the field against.
         */
        if (!FormToken::isIssued($request, $token)) {
            $response->headers->setCookie(FormToken::cookie($request, $token, $manager->getPrefix()));
        }

        return $response;
    }

    /**
     * One file on a page of its own: its facts, its preview and its public address.
     *
     * A SECOND ROUTE ON THE EXISTING MOUNT, never a mount of its own (ADR 0022). The reasoning
     * sits in `AdminManager::mountRoutes()`, where the route is declared.
     *
     * A NON-NUMERIC OR UNKNOWN ID IS A 404, the stance `FormController::load()` takes for the
     * same situation: a hand-typed address must not reach the core's debug page, and an empty
     * page would read like a file that exists and holds nothing.
     *
     * THE FOLDER IS RESOLVED THROUGH THE TREE and not through the record's nested folder object.
     * The tree is already the one place in this controller that knows a folder's title, and it
     * is asked for only when it may be read — without that right the folder line is left out
     * and the rest of the page stays, the additive masking of ADR 0019. The listing above drops
     * its whole column on the same condition.
     */
    public function detailAction(Request $request, string $id): Response
    {
        if (($refusal = $this->guard()) !== null) {
            return $refusal;
        }

        $manager = $this->app[AdminManager::CONTAINER_KEY];

        if (!in_array(self::ENTITY_FILE, $manager->getEntities(), true)) {
            return new Response('', 404);
        }

        if (!$this->mayRead(self::ENTITY_FILE)) {
            return $this->accessDeniedPage(self::ENTITY_FILE);
        }

        /*
         * A POST IS THE METADATA FORM, A GET IS THE PAGE — the split `filesAction()` makes for
         * the same reason: the mount is `match()`, so the method is decided here and not by the
         * router. A GET is never an error on this route.
         */
        if ($request->isMethod('POST')) {
            return $this->saveMetadata($request, $manager, $id);
        }

        return $this->renderDetail($request, $manager, $id);
    }

    /**
     * Saving the three metadata fields of one file (003-003-0004).
     *
     * `/api/update` BY SUB-REQUEST, NOT `/file` (ADR 0022). `alias`, `title` and `altText` are
     * fields of `PIM\File`, and for fields of an entity `/api/update` is the core's write path —
     * the same one renaming, moving and deleting take. `/file` accepts uploads and nothing else.
     *
     * A REFUSAL RE-RENDERS, A SUCCESS REDIRECTS, and the asymmetry is the whole point. The three
     * write paths of the listing answer every outcome with a 303 because each carries one field;
     * here three fields are in play, and a redirect would hand the editor back an empty form with
     * a sentence about what they just lost. So a refusal comes back as the page with the typed
     * values still in it, and only the success leaves with a 303 — which also keeps a reload from
     * repeating the write.
     *
     * NO `_format=json` BRANCH. The two-sided answer of ADR 0021 exists for the upload, where an
     * XHR reports per file; this form is submitted by the browser and has no second caller.
     */
    private function saveMetadata(Request $request, AdminManager $manager, string $id): Response
    {
        $values = array();

        foreach (self::METADATA_FIELDS as $property) {
            $submitted = $request->request->get($property);
            $values[$property] = is_string($submitted) ? trim($submitted) : '';
        }

        if (!FormToken::verify($request)) {
            /*
             * NOT A CORE FINDING, SO IT CARRIES NO FIELD — `FormController::save()` takes the
             * same stance. No single field is wrong here, so the sentence goes above the form.
             */
            return $this->renderDetail($request, $manager, $id, $values, array(),
                'Das Formular ist abgelaufen oder wurde nicht von dieser Seite abgeschickt. Bitte erneut absenden.');
        }

        if (!$this->mayWrite(self::ENTITY_FILE)) {
            /*
             * THE FORM IS NOT RENDERED WITHOUT THIS RIGHT, so getting here means the post did not
             * come from the page. It is still answered as a page and not as a blank 403, the
             * stance `write()` takes: the read permission above already said these files are the
             * editor's business.
             */
            return $this->renderDetail($request, $manager, $id, null, array(),
                'Für diese Änderung fehlt dir die Berechtigung — es wurde nichts geändert.');
        }

        $tooLong = array();

        foreach ($values as $property => $value) {
            /*
             * COUNTED IN CHARACTERS, NOT BYTES. The column counts characters, and `strlen()` on
             * a German title would refuse a value the database would have taken.
             */
            if (mb_strlen($value) > self::METADATA_MAX_LENGTH) {
                $tooLong[$property] = sprintf(
                    'Diese Angabe ist zu lang — höchstens %d Zeichen.',
                    self::METADATA_MAX_LENGTH
                );
            }
        }

        if ($tooLong !== array()) {
            return $this->renderDetail($request, $manager, $id, $values, $tooLong);
        }

        /*
         * AN EMPTY FIELD IS SENT AS THE EMPTY STRING, AND NOT AS `null` — measured, after `null`
         * was written here first.
         *
         * All three columns are nullable, so SQL NULL would be writable in principle. The core
         * does not pass it on: `Classes/Types/StringType::toDatabase()` answers every empty value
         * with `$object->setX('')`, so a cleared field becomes `''` whichever of the two is sent.
         * Sending `null` would therefore claim a distinction the core does not keep, and the next
         * reader of this method would believe it holds.
         *
         * The consequence is worth stating rather than hiding: a project reading these fields
         * through the API sees `''` for "cleared", never NULL. Only the three fields of this form
         * are sent, so `description` keeps whatever it had (ADR 0022).
         */
        $envelope = $this->callCore($request, '/api/update', array(
            'entity' => self::ENTITY_FILE,
            'id'     => $id,
            'data'   => $values,
        ));

        if (!$envelope['ok']) {
            $property = FieldError::property($envelope['error'], self::METADATA_FIELDS);
            $message  = FieldError::message($envelope['error'], $envelope['readable']);

            /*
             * THE FINDING GOES TO ITS FIELD WHEN THE FIELD IS KNOWN, otherwise above the form —
             * the decision `FormController::reject()` makes, with the same single guess in
             * `FieldError` and the same fallback. The core names no field of its own (gap L19).
             */
            return $property === null
                ? $this->renderDetail($request, $manager, $id, $values, array(), $message)
                : $this->renderDetail($request, $manager, $id, $values, array($property => $message));
        }

        /*
         * 303 TO THIS FILE'S OWN PAGE, with the report in the query — `back()` builds exactly
         * that when it is handed an address and no folder. A reload of the destination is then a
         * GET and cannot write again.
         */
        return self::back($manager->getPrefix().'/files/'.rawurlencode($id), null, array('done' => self::METADATA));
    }

    /**
     * The file's page itself — optionally carrying what a refused save had typed into it.
     *
     * SPLIT OUT OF `detailAction()` SO THERE IS ONE PAGE, not one for reading and one for a
     * rejection. `FormController` learned the same thing: two render paths for the same page
     * drift, and the one that drifts is the rejection path, which is the one nobody looks at.
     *
     * @param array<string,string>|null $values      Submitted values to keep, or `null` for the record's own
     * @param array<string,string>      $fieldErrors Message per property
     */
    private function renderDetail(
        Request $request,
        AdminManager $manager,
        string $id,
        ?array $values = null,
        array $fieldErrors = array(),
        ?string $error = null
    ): Response {
        /*
         * THE ID IS NOT CHECKED FOR A FORMAT, and that is deliberate — measured, after the
         * opposite was written here first.
         *
         * `Base::$id` is mapped with `APPCMS_ID_TYPE`/`APPCMS_ID_STRATEGY`, so the form of an id
         * is the installation's decision: the harness runs on UUIDs, a project on `AUTO` gets
         * integers. A `ctype_digit()` guard would have answered 404 for every real file here,
         * and a UUID pattern would do the same the other way round. `FormController` passes its
         * `{id}` through for the same reason.
         *
         * What is left is the lookup itself: an id that matches no record is `null`, one the
         * editor may not read throws — both become the 404 below.
         */

        $api = new Api($this->app, $request);

        try {
            $record = $api->getSingle(self::ENTITY_FILE, $id);
        } catch (ContentflyException $denied) {
            /*
             * `getSingle()` THROWS FOR A RECORD THE EDITOR MAY NOT READ, and that is caught here
             * rather than turned into a 403: the read permission on the entity was answered
             * above, so what is left is the core's per-record rule (ADR 0019) — for the reader
             * the file is simply not there.
             */
            return new Response('', 404);
        }

        if (!is_object($record)) {
            return new Response('', 404);
        }

        $base = $manager->getPrefix().'/files/';

        $name = self::text($record->name ?? null);
        $type = self::text($record->type ?? null);

        $mayReadFolders = $this->mayRead(self::ENTITY_FOLDER);
        $tree           = $mayReadFolders ? $api->getTree2(self::ENTITY_FOLDER) : null;

        $folderId = self::folderId($record);
        $node     = ($tree !== null && $folderId !== null) ? self::find($tree, $folderId) : null;

        $preview = self::preview($id, $name, $type, $manager->getThumbnailAlias());

        $aliases  = $manager->getThumbnailAliases();
        $variants = self::variants($id, $name, $type, $aliases);

        $controllers = array();

        if ($preview !== null) {
            $controllers['admin-file-preview'] = 'admin/file-preview';
        }

        /*
         * THE VARIANT MODULE IS REGISTERED EXACTLY WHEN THERE IS A LIST, the rule the listing
         * follows for its own two modules: registering it for a page without entries would load
         * a module whose elements never exist.
         */
        if ($variants !== array()) {
            $controllers['admin-file-variant'] = 'admin/file-variant';
        }

        $mayWrite = $this->mayWrite(self::ENTITY_FILE);

        /*
         * THE FORM'S VALUES COME FROM THE SUBMISSION WHEN THERE WAS ONE, otherwise from the
         * record. That is what keeps a refused save from handing back an empty mask — and it is
         * the only reason this method takes `$values` at all.
         */
        $labels = array('alias' => 'Kurzname', 'title' => 'Titel', 'altText' => 'Alternativtext');

        $fields = array();

        foreach (self::METADATA_FIELDS as $property) {
            $fields[] = array(
                'property'  => $property,
                'label'     => $labels[$property],
                'value'     => $values === null ? self::text($record->{$property} ?? null) : ($values[$property] ?? ''),
                'error'     => $fieldErrors[$property] ?? null,
                'maxlength' => self::METADATA_MAX_LENGTH,
            );
        }

        $token = FormToken::issue($request);

        $html = $this->app[TemplateRenderer::CONTAINER_KEY]->render('file.html.twig', array(
            'title'      => $name.' — '.$manager->getTitle(),
            'stylesheet' => $manager->assetUrl('admin.css'),
            'importmap'  => Importmap::scriptTag($manager),
            'tokenStyle' => TokenStyle::styleTag($manager->getTokens()),
            'fontFaces' => FontFaces::styleTag($manager->getFonts()),
            'menu'       => $this->app[MenuBuilder::CONTAINER_KEY]->build(),
            'logoutUrl'  => $manager->getPrefix().'/logout',
            'homeUrl'     => $manager->getPrefix().'/',
            'brand'       => $manager->getBrand(),
            'breadcrumb'  => array(
                array('label' => 'Dateien', 'url' => $base),
                array('label' => $name === '' ? self::EMPTY_CELL : $name),
            ),
            'controllers' => $controllers,
            'rootUrl'     => $base,
            'name'        => $name === '' ? self::EMPTY_CELL : $name,
            'type'        => $type === '' ? self::EMPTY_CELL : $type,
            'size'        => self::humanSize($record->size ?? null),
            'created'     => self::moment($record->created ?? null),
            'preview'     => $preview,
            'badge'       => self::badge($type),
            'variants'    => $variants,
            /*
             * THE TWO EMPTY CASES ARE TOLD APART. No aliases configured and a file that cannot
             * have derivatives are different facts, and only here is it known which applies —
             * the template says the fitting sentence or nothing at all.
             */
            'hasAliases'      => $aliases !== array(),
            'isThumbnailable' => in_array($type, self::THUMBNAILABLE, true),
            'original'    => self::original($id, $name),
            /*
             * `null` FOR BOTH MEANS "SAY NOTHING ABOUT THE FOLDER". It is the same value for two
             * different reasons — the file lies outside the folders, or the editor may not read
             * them — and the template says which, because only here is the difference known.
             */
            'folderTitle' => $node === null ? null : (($node['title'] ?? '') === '' ? self::EMPTY_CELL : (string) $node['title']),
            'folderUrl'   => $node === null ? null : self::url($base, (string) $node['id'], 1),
            'mayReadFolders' => $mayReadFolders,
            /*
             * `isRoot` IS ONLY CLAIMED WHEN THE FOLDERS MAY BE READ, and that is measured rather
             * than assumed: without the right, `toValueObject()` leaves the masked join empty, so
             * a file **inside** a folder arrives with no folder at all. Derived from `$folderId`
             * alone the page stated „Ausserhalb der Ordner" for it — an untruth, and the one
             * reading a missing right must never produce.
             *
             * THIS CONDITION CARRIES THE RULE ON ITS OWN. The template asks `isRoot` in the
             * ordinary order and does not re-check the right; the sabotage run of 003-003-0005
             * is why it is that way round — with the check in both places neither could be shown
             * to work, and the data being true is the better of the two to keep.
             */
            'isRoot'         => $mayReadFolders && $folderId === null,
            'mayWrite'    => $mayWrite,
            'fields'      => $fields,
            'error'       => $error,
            'formUrl'     => $base.rawurlencode($id),
            'token'       => $token,
            'tokenField'  => FormToken::FIELD,
            'actionField' => self::ACTION_FIELD,
            'metadata'    => self::METADATA,
            /*
             * THE REPORT IS READ FROM THE QUERY, the way the listing reads it: the successful
             * save left with a 303, so the sentence it wants to show travels in the address and
             * not in a session.
             */
            'report'      => self::report($request),
        ));

        $response = new Response($html, 200, array('Content-Type' => 'text/html; charset=UTF-8'));

        /*
         * THE TOKEN'S COOKIE IS SET THE WAY THE LISTING SETS IT. Without it
         * `FormToken::verify()` has nothing to compare the field against, and the metadata form
         * would be refused as expired on a browser that reached this page first.
         */
        if (!FormToken::isIssued($request, $token)) {
            $response->headers->setCookie(FormToken::cookie($request, $token, $manager->getPrefix()));
        }

        return $response;
    }

    /**
     * Renaming, moving and deleting one file.
     *
     * FILES ONLY, NEVER FOLDERS (ADR 0020). The tree is navigation in this story; deleting a
     * folder that still holds files is a decision of its own — refuse it, or take the contents
     * with it — and this story does not carry it.
     *
     * IT REPORTS RATHER THAN 403s, the stance `BulkController` takes for the same situation: the
     * read permission above already answered whether these files are the editor's business, and
     * a missing write or delete right is an ordinary outcome of a form post. A blank 403 would
     * leave the editor on a page they have to navigate away from.
     *
     * THE RETURN ADDRESS IS WHERE THE EDITOR CAME FROM, carried as a field rather than taken from
     * the referrer. It is deliberately the *origin* folder and not the move target: after moving a
     * file out of a folder the editor is still working in that folder, and the report says where
     * the file went.
     */
    private function write(Request $request, string $base): Response
    {
        $from = $request->request->get(self::PARAM_FOLDER);
        $from = is_string($from) && $from !== '' ? $from : null;

        /*
         * THE ACTION IS READ BEFORE THE TOKEN IS CHECKED, and only because the *shape* of the
         * answer depends on it: a refused upload still has to refuse in the format its caller
         * asked for. Nothing acts on the value before the check — the token gates every write
         * below exactly as before, and `_format` is a form field, never a permission.
         */
        $action = $request->request->get(self::ACTION_FIELD);

        if (!FormToken::verify($request)) {
            return self::answer($request, $base, $from, array('done' => 'expired'));
        }

        /*
         * THE UPLOAD IS HANDLED BEFORE THE `id` CHECK BECAUSE IT HAS NO `id` — it creates a
         * record instead of addressing one. Forwarding one would not be a harmless extra either:
         * with an `id`, the core's `uploadAction` is the overwrite path and *replaces* that file
         * (`Controller/FileController.php:143`, `:157`).
         */
        if ($action === self::UPLOAD) {
            return $this->upload($request, $base, $from);
        }

        /*
         * DAS ANLEGEN HAT KEINE `id`, wie der Upload: Es erzeugt einen Datensatz, statt einen
         * anzusprechen. Deshalb steht es vor der Pruefung darauf.
         */
        if ($action === self::FOLDER_CREATE) {
            return $this->createFolder($request, $base, $from);
        }

        $id = $request->request->get('id');

        if (!is_string($id) || $id === '') {
            return self::answer($request, $base, $from, array('done' => 'missing'));
        }

        if ($action === self::DELETE) {
            if (!$this->mayDelete(self::ENTITY_FILE)) {
                return self::answer($request, $base, $from, array('done' => 'forbidden'));
            }

            $status   = null;
            $envelope = $this->callCore($request, '/api/delete', array(
                'entity' => self::ENTITY_FILE,
                'id'     => $id,
            ), array(), $status);

            return self::answer($request, $base, $from, self::outcome(self::DELETE, $envelope, $status));
        }

        if ($action === self::RENAME || $action === self::MOVE) {
            if (!$this->mayWrite(self::ENTITY_FILE)) {
                return self::answer($request, $base, $from, array('done' => 'forbidden'));
            }

            if ($action === self::RENAME) {
                $name = $request->request->get('name');

                if (!is_string($name) || trim($name) === '') {
                    return self::answer($request, $base, $from, array('done' => 'name'));
                }

                /*
                 * EIN UNVERAENDERTER NAME LOEST NICHTS AUS (000-002-0013).
                 *
                 * Das Feld traegt den aktuellen Namen bereits als Wert, also ist der haeufigste
                 * Druck auf „Umbenennen" der auf einen Namen, der schon so lautet — etwa weil
                 * jemand ausprobiert, was der Knopf tut. Ohne diese Pruefung meldet die Seite
                 * danach „Die Datei ist umbenannt", obwohl nichts passiert ist, und der Hinweis
                 * zur oeffentlichen Adresse erscheint fuer eine Aenderung, die es nicht gab.
                 *
                 * DER ALTE NAME KOMMT AUS DEM FORMULAR, nicht aus einem zweiten Core-Aufruf. Wer
                 * ihn faelscht, erreicht damit genau nichts: Das Schlimmste ist ein Umbenennen,
                 * das als „unveraendert" gemeldet wird oder umgekehrt — kein Schreibvorgang, den
                 * es sonst nicht gaebe.
                 */
                $vorher = $request->request->get('nameVorher');

                if (is_string($vorher) && trim($name) === trim($vorher)) {
                    return self::answer($request, $base, $from, array('done' => 'unchanged'));
                }

                $data = array('name' => trim($name));
            } else {
                $target = $request->request->get('target');

                /*
                 * THE EMPTY TARGET IS THE ROOT, and it has to travel as `null` rather than as the
                 * `-1` the *filter* uses: `-1` is the core's convention for "where the relation is
                 * unset" in a `where`, not a value one can write into the relation.
                 */
                $target = is_string($target) && $target !== '' ? $target : null;

                /*
                 * MOVING INTO A FOLDER NEEDS THE RIGHT ON FOLDERS, not only the one on files. The
                 * write right above covers the file whose `folder` changes; the folder itself is
                 * only *referenced*, and a reference to records the editor may not read is the
                 * same question `OptionsController` asks about a relation target (007-002-0001).
                 * `mayRead` is therefore the question and not `mayWrite`: a move does not change
                 * the folder, it points at it.
                 *
                 * `mayRead(self::ENTITY_FOLDER)` STEERED ONLY THE DISPLAY so far (`:214`, `:553`)
                 * — which folders the editor is offered. A hand-built post naming a folder id went
                 * around that entirely, and the target was written unchecked.
                 *
                 * ONLY WHEN A FOLDER IS NAMED. An empty target is the root and references no
                 * folder, so moving a file *out* of one stays possible — refusing that would turn
                 * the folder right back into a file right under another name.
                 *
                 * ENTITY-WIDE, NOT PER FOLDER. Whether one particular folder is this editor's
                 * under `OWN` or `GROUP` stays the core's decision (ADR 0019 §4).
                 */
                if ($target !== null && !$this->mayRead(self::ENTITY_FOLDER)) {
                    return self::answer($request, $base, $from, array('done' => 'forbidden'));
                }

                $data = array('folder' => $target);
            }

            $status   = null;
            $envelope = $this->callCore($request, '/api/update', array(
                'entity' => self::ENTITY_FILE,
                'id'     => $id,
                'data'   => $data,
            ), array(), $status);

            return self::answer($request, $base, $from, self::outcome($action, $envelope, $status));
        }

        if ($action === self::FOLDER_RENAME) {
            return $this->renameFolder($request, $base, $from, $id);
        }

        if ($action === self::FOLDER_DELETE) {
            return $this->deleteFolder($request, $base, $from, $id);
        }

        return self::answer($request, $base, $from, array('done' => 'unknown'));
    }

    /**
     * Einen Ordner loeschen — nach der Rueckfrage aus ADR 0048.
     *
     * DIE DATEIEN WERDEN ZUERST BEHANDELT, DANN DER ORDNER. Andersherum waere der Ordner weg und
     * seine Dateien zeigten auf einen Eintrag, den es nicht mehr gibt; was ein Abbruch
     * hinterlaesst, waere dann nicht mehr zu reparieren. So ist der schlimmste Zwischenstand ein
     * halb geraeumter Ordner, der noch da ist.
     *
     * EIN ORDNER MIT UNTERORDNERN WIRD NICHT GELOESCHT. Ein Ast loescht beliebig viel auf
     * einmal, und „eine Ebene hoeher" waere dort nicht mehr eindeutig — die Dateien kaemen aus
     * verschiedenen Tiefen. Begruendung in ADR 0048.
     */
    private function deleteFolder(Request $request, string $base, ?string $from, string $id): Response
    {
        if (!$this->mayDelete(self::ENTITY_FOLDER)) {
            return self::answer($request, $base, $from, array('done' => 'forbidden'));
        }

        $modus = $request->request->get('modus');

        if ($modus !== self::FOLDER_FILES_MOVE && $modus !== self::FOLDER_FILES_DELETE) {
            return self::answer($request, $base, $from, array('done' => 'folder-mode'));
        }

        $api  = new Api($this->app, $request);
        $tree = $api->getTree2(self::ENTITY_FOLDER);
        $pfad = is_array($tree) ? self::pathTo($tree, $id) : array();

        if ($pfad === array()) {
            return self::answer($request, $base, $from, array('done' => 'missing'));
        }

        $knoten = $pfad[count($pfad) - 1];

        if (($knoten['childs'] ?? array()) !== array()) {
            return self::answer($request, $base, $from, array('done' => 'folder-has-children'));
        }

        if ($modus === self::FOLDER_FILES_DELETE && !$this->mayDelete(self::ENTITY_FILE)) {
            return self::answer($request, $base, $from, array('done' => 'forbidden'));
        }

        if ($modus === self::FOLDER_FILES_MOVE && !$this->mayWrite(self::ENTITY_FILE)) {
            return self::answer($request, $base, $from, array('done' => 'forbidden'));
        }

        $oben = count($pfad) > 1 ? (string) ($pfad[count($pfad) - 2]['id'] ?? '') : '';
        $zahl = 0;

        foreach (self::folderFileIds($api, $id) as $datei) {
            $status   = null;
            $envelope = $modus === self::FOLDER_FILES_DELETE
                ? $this->callCore($request, '/api/delete', array(
                    'entity' => self::ENTITY_FILE,
                    'id'     => $datei,
                ), array(), $status)
                : $this->callCore($request, '/api/update', array(
                    'entity' => self::ENTITY_FILE,
                    'id'     => $datei,
                    'data'   => array(self::PARAM_FOLDER => $oben === '' ? null : $oben),
                ), array(), $status);

            if (($envelope['ok'] ?? false) !== true) {
                return self::answer($request, $base, $from, self::outcome(self::FOLDER_DELETE, $envelope, $status));
            }

            $zahl++;
        }

        $status   = null;
        $envelope = $this->callCore($request, '/api/delete', array(
            'entity' => self::ENTITY_FOLDER,
            'id'     => $id,
        ), array(), $status);

        /*
         * WELCHER DER BEIDEN WEGE GEGANGEN WURDE, STEHT IM ERGEBNIS-CODE und nicht in einem
         * selbst gesetzten Text: Die Antwort ist ein Redirect, und der traegt nur `done=` —
         * den Satz baut die naechste Seite daraus neu. Ein hier geschriebener Text kaeme nie an.
         */
        $erledigt = $envelope['ok'] ?? false;
        $code     = $modus === self::FOLDER_FILES_DELETE ? 'folder-deleted-with-files' : 'folder-deleted-moved';

        return self::answer(
            $request,
            $base,
            $oben === '' ? null : $oben,
            $erledigt === true && $zahl > 0
                ? array('done' => $code)
                : self::outcome(self::FOLDER_DELETE, $envelope, $status)
        );
    }

    /**
     * Die Ids aller Dateien eines Ordners.
     *
     * @return list<string>
     */
    private static function folderFileIds(Api $api, string $folder): array
    {
        /*
         * SEITE 1 UND EINE GROSSE SEITENGROESSE, NICHT DIE VORGABEN. `getList()` zaehlt Seiten
         * ab 1; mit der Vorgabe `0` kommt **nichts** zurueck, und ein Loeschvorgang haette dann
         * stillschweigend keine einzige Datei behandelt — genau das ist beim ersten Lauf
         * dieses Gates passiert. Geblaettert wird, bis eine Seite nicht mehr voll ist, damit
         * ein Ordner mit vielen Dateien nicht halb geraeumt wird.
         */
        $proSeite = 200;
        $seite    = 1;
        $ids      = array();

        do {
            $result  = $api->getList(
                self::ENTITY_FILE,
                array(self::PARAM_FOLDER => $folder),
                array('name' => 'ASC'),
                null,
                array('id', 'name', 'folder'),
                null,
                false,
                $seite,
                $proSeite
            );
            $records = is_array($result) ? ($result['objects'] ?? array()) : array();
            $records = is_array($records) ? $records : array();

            foreach ($records as $record) {
                /*
                 * DER CORE LIEFERT OBJEKTE, NICHT ARRAYS. Eine Entnahme ueber `$record['id']`
                 * trifft nichts und wirft auch nicht — sie liefert still `null`. Der erste
                 * Lauf dieses Loeschvorgangs hat deshalb **null Dateien** behandelt und den
                 * Ordner trotzdem entfernt; die Dateien blieben zurueck. Beide Formen werden
                 * gelesen, weil die Zusage des Cores dazu nirgends steht.
                 */
                $wert = is_object($record)
                    ? ($record->id ?? null)
                    : (is_array($record) ? ($record['id'] ?? null) : null);

                if (is_string($wert) && $wert !== '') {
                    $ids[] = $wert;
                }
            }

            $seite++;
        } while (count($records) === $proSeite);

        return $ids;
    }

    /**
     * Einen Ordner anlegen — unterhalb des gerade geoeffneten, sonst auf oberster Ebene.
     */
    private function createFolder(Request $request, string $base, ?string $from): Response
    {
        if (!$this->mayWrite(self::ENTITY_FOLDER)) {
            return self::answer($request, $base, $from, array('done' => 'forbidden'));
        }

        $name = $request->request->get('name');

        if (!is_string($name) || trim($name) === '') {
            return self::answer($request, $base, $from, array('done' => 'name'));
        }

        $data = array('title' => trim($name));

        /*
         * DER NEUE ORDNER ENTSTEHT DORT, WO DER BEARBEITER STEHT. Alles andere waere eine
         * Ueberraschung: Er hat sich in einen Ordner geklickt und legt dort an.
         */
        if (is_string($from) && $from !== '') {
            $data[self::TREE_PARENT] = $from;
        }

        $status   = null;
        $envelope = $this->callCore($request, '/api/insert', array(
            'entity' => self::ENTITY_FOLDER,
            'data'   => $data,
        ), array(), $status);

        return self::answer($request, $base, $from, self::outcome(self::FOLDER_CREATE, $envelope, $status));
    }

    /**
     * Einen Ordner umbenennen.
     */
    private function renameFolder(Request $request, string $base, ?string $from, string $id): Response
    {
        if (!$this->mayWrite(self::ENTITY_FOLDER)) {
            return self::answer($request, $base, $from, array('done' => 'forbidden'));
        }

        $name = $request->request->get('name');

        if (!is_string($name) || trim($name) === '') {
            return self::answer($request, $base, $from, array('done' => 'name'));
        }

        if (trim($name) === trim((string) $request->request->get('nameVorher'))) {
            return self::answer($request, $base, $from, array('done' => 'unchanged'));
        }

        $status   = null;
        $envelope = $this->callCore($request, '/api/update', array(
            'entity' => self::ENTITY_FOLDER,
            'id'     => $id,
            'data'   => array('title' => trim($name)),
        ), array(), $status);

        return self::answer($request, $base, $from, self::outcome(self::FOLDER_RENAME, $envelope, $status));
    }

    /**
     * Uploading one file into the folder the editor is looking at.
     *
     * THE UPLOADED FILE IS PASSED THROUGH UNTOUCHED, never rebuilt. The core stores it with
     * `move_uploaded_file()` (`Controller/FileController.php:271`, `:331`), which accepts only a
     * genuine PHP upload and fails **silently** for anything else — a freshly constructed
     * `UploadedFile` would look correct here and store nothing.
     *
     * THE TARGET IS THE FOLDER THE EDITOR CAME FROM, and for this one action that is also the
     * return address: the drop zone belongs to the folder currently open, and that is where the
     * editor stays. An absent folder is the root, which the core reaches by being told nothing.
     *
     * NO TYPE CHECK OF ITS OWN. `uploadAccept` is the browser's pre-check (ADR 0021); what is
     * really permitted sits in the core's `FILE_ALLOWED_TYPES` and the extension blocklist of
     * `Classes/File/UploadValidator.php`, and the validator's verdict travels back as the code
     * `outcome()` keeps.
     */
    private function upload(Request $request, string $base, ?string $folder): Response
    {
        if (!$this->mayWrite(self::ENTITY_FILE)) {
            return self::answer($request, $base, $folder, array('done' => 'forbidden'));
        }

        $file = $request->files->get(self::CORE_UPLOAD_FIELD);

        if (!$file instanceof UploadedFile) {
            return self::answer($request, $base, $folder, array('done' => 'missing'));
        }

        $status   = null;
        $envelope = $this->callCore(
            $request,
            self::CORE_UPLOAD_ROUTE,
            $folder === null ? array() : array(self::PARAM_FOLDER => $folder),
            array(self::CORE_UPLOAD_FIELD => $file),
            $status
        );

        return self::answer($request, $base, $folder, self::outcome(self::UPLOAD, $envelope, $status));
    }

    /**
     * The answer to a write, in the shape the caller asked for.
     *
     * TWO SHAPES, ONE VERDICT (ADR 0021). The redirect is what a plain form post needs, and the
     * drop zone *is* a plain form when the browser runs no JavaScript. An `XMLHttpRequest` cannot
     * use a redirect: it needs the verdict for this one file, and it needs to tell a size problem
     * from a rejected extension so the right row can say the right thing.
     *
     * THE SENTENCE COMES FROM THE SAME TABLE EITHER WAY. The JSON carries the finished text
     * instead of a code to be translated in the browser, so the wording lives in one place and
     * the uploading controller cannot drift from what the page itself would have said.
     *
     * @param array<string,string> $report
     */
    private static function answer(Request $request, string $base, ?string $folder, array $report): Response
    {
        if (!self::wantsJson($request)) {
            return self::back($base, $folder, $report);
        }

        $sentence = self::sentence($report);

        /*
         * 200 EVEN FOR A REFUSAL, exactly as the redirect answers 303 for one: this route handled
         * the request, and what the core made of the write is the payload. The caller reads `ok`
         * and has one place to look instead of two.
         */
        return new Response(
            (string) json_encode(array(
                'ok'   => $sentence !== null && $sentence['ok'],
                'done' => $report['done'] ?? '',
                'code' => $report['code'] ?? '',
                'text' => $sentence === null ? '' : $sentence['text'],
            ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            200,
            array('Content-Type' => 'application/json; charset=UTF-8')
        );
    }

    /** Whether this submission asked for the machine-readable answer rather than the redirect. */
    private static function wantsJson(Request $request): bool
    {
        return ($request->request->all()[self::FORMAT_FIELD] ?? null) === self::FORMAT_JSON;
    }

    /**
     * What the report carries after the core has answered.
     *
     * A FAILURE KEEPS THE CORE'S CODE rather than being flattened into "did not work". The code is
     * what distinguishes a name that is already taken from a record somebody else deleted in the
     * meantime, and the editor can act on the difference.
     *
     * WITHOUT AN ENVELOPE THE HTTP STATUS IS WHAT IS LEFT, and for the upload that is the whole
     * point. `/file/upload` does not answer an envelope when it refuses: the validator throws a
     * `ContentflyException`, and the core's handler only builds the envelope for a request whose
     * content type it recognises — `AcceptHeader::fromString()` does not match
     * `multipart/form-data` once the mandatory `boundary` parameter is attached, so with
     * `APP_DEBUG` on an upload refusal comes back as the debug page (gap L26, measured). Reading
     * a code out of that page would be the text-guessing `Schema\Envelope` refuses to do, so the
     * status takes over — 413 and 415 are exactly the two cases that have to stay apart.
     *
     * THE OTHER WRITE PATHS PASS IT TOO, SINCE 007-001-0004. They reach `/api/*` and shared the
     * same gap this once deferred to "a task of its own": without an envelope they reported an
     * empty code, so a refused delete and a refused rename both read as "failed" with no reason
     * at all. They now hand their status over as well, and `sentence()` turns the ones that mean
     * something into a sentence rather than printing `HTTP 413` at an editor.
     *
     * @param array{ok: bool, readable: bool, data: mixed, error: array<string,mixed>|null} $envelope
     *
     * @return array<string,string>
     */
    private static function outcome(string $action, array $envelope, ?int $status = null): array
    {
        if ($envelope['ok']) {
            return array('done' => $action);
        }

        $code = is_array($envelope['error']) ? ($envelope['error']['code'] ?? null) : null;

        if (!is_string($code) || $code === '') {
            $code = !$envelope['readable'] && $status !== null ? 'HTTP '.$status : '';
        }

        return array('done' => 'failed', 'code' => $code);
    }

    /**
     * Back to where the action came from, as a redirect, with the report in the query.
     *
     * 303 AND NOT 302, so a reload of the destination is a GET and cannot repeat the action.
     *
     * THE ADDRESS IS A PARAMETER, not always the listing: handed a file's own page and no folder,
     * this returns the editor there — which is where a saved metadata form belongs.
     */
    private static function back(string $base, ?string $folder, array $report): Response
    {
        $params = $report;

        if ($folder !== null) {
            $params[self::PARAM_FOLDER] = $folder;
        }

        return new Response('', 303, array(
            'Location' => $params === array() ? $base : $base.'?'.http_build_query($params),
        ));
    }

    /**
     * The sentence the page shows about the action that just ran, or `null` when none did.
     *
     * @return array{ok: bool, text: string}|null
     */
    private static function report(Request $request): ?array
    {
        $done = $request->query->get('done');

        if (!is_string($done) || $done === '') {
            return null;
        }

        $code = $request->query->get('code');

        return self::sentence(array(
            'done' => $done,
            'code' => is_string($code) ? $code : '',
        ));
    }

    /**
     * The sentence one report deserves — the page's and the JSON answer's single source.
     *
     * SPLIT OUT OF `report()` SO THERE IS ONE WORDING, not one per output. The uploading
     * controller shows these texts next to its rows; drafting them again in JavaScript would
     * have let the two drift apart, and the drift would only ever show up in the failure cases
     * nobody looks at twice.
     *
     * @param array<string,string> $report
     *
     * @return array{ok: bool, text: string}|null
     */
    private static function sentence(array $report): ?array
    {
        $done = $report['done'] ?? '';

        if ($done === '') {
            return null;
        }

        $refusals = array(
            'expired'   => 'Die Aktion ist abgelaufen oder wurde nicht von dieser Seite abgeschickt. Bitte erneut absenden.',
            'missing'   => 'Es war keine Datei angegeben — es wurde nichts geändert.',
            'forbidden' => 'Für diese Aktion fehlt dir die Berechtigung — es wurde nichts geändert.',
            'name'      => 'Ohne Namen lässt sich die Datei nicht umbenennen — es wurde nichts geändert.',
            'unchanged' => 'Der Name war schon so — es wurde nichts geändert.',
            'folder-mode' => 'Es war nicht angegeben, was mit den Dateien geschehen soll — es wurde nichts geändert.',
            'folder-has-children' => 'Dieser Ordner enthält Unterordner. Löse sie zuerst auf — es wurde nichts geändert.',
            'unknown'   => 'Die Aktion ist unbekannt — es wurde nichts geändert.',
        );

        if (isset($refusals[$done])) {
            return array('ok' => false, 'text' => $refusals[$done]);
        }

        if ($done === 'failed') {
            $code = $report['code'] ?? '';

            /*
             * THE REASONS THE CORE CAN ACTUALLY GIVE, BY BOTH NAMES IT GIVES THEM BY.
             *
             * `Classes/File/UploadValidator.php` throws exactly two kinds for a file —
             * `contentfly_file_too_large` with status 413 (over `upload_max_filesize`, over the
             * core's own limit, or over `FILE_IMAGE_MAX_PIXELS`) and
             * `contentfly_file_invalid_type` with 415 (extension, declared type, unreadable
             * header, or a mismatch between header and declaration). There is no third.
             *
             * BOTH SPELLINGS ARE MAPPED BECAUSE WHICH ONE ARRIVES DEPENDS ON `APP_DEBUG`. With
             * it off the core answers an envelope and `outcome()` takes the message code; with
             * it on the refusal comes back as the debug page, `Envelope::read()` finds nothing
             * to decode, and the HTTP status is all that is left — which on that path is the
             * debug page's own 500, not the exception's 413. Measured: a refused upload against
             * the development harness reports `HTTP 500`. So the status entries below are the
             * production spelling of the same two refusals, the code entries the one that
             * actually appears there, and the generic fallback still catches the harness case
             * honestly rather than claiming a reason.
             *
             * THE TYPE SENTENCE IS WORD FOR WORD THE ONE THE BROWSER ALREADY USES
             * (`public/controllers/upload_controller.js`, the pre-check before a file is even
             * sent). The same refusal said twice in two wordings reads like two different
             * problems.
             */
            $tooLarge = 'Die Datei ist größer, als dieser Server annimmt — sie wurde nicht '
                .'übertragen. Die Grenze lässt sich nur am Server ändern.';
            $badType  = 'Diese Datei hat einen Typ, der hier nicht vorgesehen ist — sie wurde '
                .'nicht übertragen.';

            $reasons = array(
                'contentfly_file_too_large'    => $tooLarge,
                'HTTP 413'                     => $tooLarge,
                'contentfly_file_invalid_type' => $badType,
                'HTTP 415'                     => $badType,
                'HTTP 403'                     => 'Für diese Datei fehlt dir die Berechtigung — es '
                    .'wurde nichts geändert.',
            );

            if (isset($reasons[$code])) {
                return array('ok' => false, 'text' => $reasons[$code]);
            }

            return array(
                'ok'   => false,
                'text' => 'Die Aktion ist fehlgeschlagen'
                    .($code !== '' ? ' ('.$code.')' : '').' — es wurde nichts geändert.',
            );
        }

        $erfolge = array(
            self::RENAME   => 'Die Datei ist umbenannt.',
            self::MOVE     => 'Die Datei ist verschoben.',
            self::DELETE   => 'Die Datei ist gelöscht.',
            self::UPLOAD   => 'Die Datei ist hochgeladen.',
            self::METADATA => 'Die Angaben sind gespeichert.',
            self::FOLDER_CREATE => 'Der Ordner ist angelegt.',
            self::FOLDER_RENAME => 'Der Ordner ist umbenannt.',
            self::FOLDER_DELETE => 'Der Ordner ist gelöscht.',
            'folder-deleted-moved'      => 'Der Ordner ist gelöscht — seine Dateien liegen jetzt eine Ebene höher.',
            'folder-deleted-with-files' => 'Der Ordner und die Dateien darin sind gelöscht.',
        );

        return isset($erfolge[$done]) ? array('ok' => true, 'text' => $erfolge[$done]) : null;
    }

    /**
     * The folders a file can be moved into, flattened into one selectable list.
     *
     * A FLAT LIST WITH INDENTED LABELS, not a nested control: a `select` cannot nest, and the
     * depth is what tells two folders of the same name apart. The root is offered as an empty
     * value so a file can be moved out of every folder.
     *
     * @return list<array{id: string, label: string}>
     */
    private static function moveTargets(array $nodes, int $depth = 0): array
    {
        $targets = array();

        foreach ($nodes as $node) {
            $title = ($node['title'] ?? '') === '' ? self::EMPTY_CELL : (string) $node['title'];

            $targets[] = array(
                'id'    => (string) ($node['id'] ?? ''),
                'label' => str_repeat('— ', $depth).$title,
            );

            foreach (self::moveTargets($node['childs'] ?? array(), $depth + 1) as $child) {
                $targets[] = $child;
            }
        }

        return $targets;
    }

    /**
     * The tree, with a URL and an open/current marker on every node.
     *
     * THE ADDRESSES ARE BUILT HERE AND NOT IN TWIG, the rule the list view follows for the same
     * reason: a template that concatenates URLs is a second place that has to know about the
     * prefix and the parameter name.
     *
     * @return list<array<string, mixed>>
     */
    private static function treeLinks(array $nodes, string $base, ?string $current): array
    {
        $items = array();

        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');

            $items[] = array(
                'id'      => $id,
                'title'   => ($node['title'] ?? '') === '' ? self::EMPTY_CELL : $node['title'],
                'url'     => self::url($base, $id, 1),
                'current' => $id === $current,
                'childs'  => self::treeLinks($node['childs'] ?? array(), $base, $current),
            );
        }

        return $items;
    }

    /**
     * The path from the root down to the open folder, as links.
     *
     * IT IS THE WAY BACK UP, and it has to be derived rather than remembered: the editor may
     * have arrived from a bookmark, where there is no history to walk back through. In the root
     * it is empty, so the template renders no trail at all instead of a link that leads where
     * the reader already is.
     *
     * @return list<array{title: string, url: string, current: bool}>
     */
    private static function trail(array $nodes, ?string $folder, string $base): array
    {
        if ($folder === null) {
            return array();
        }

        $path = self::pathTo($nodes, $folder);
        $trail = array();

        foreach ($path as $i => $node) {
            $trail[] = array(
                'title'   => ($node['title'] ?? '') === '' ? self::EMPTY_CELL : (string) $node['title'],
                'url'     => self::url($base, (string) $node['id'], 1),
                'current' => $i === count($path) - 1,
            );
        }

        return $trail;
    }

    /**
     * The chain of nodes from the root to this id, or an empty list if it is not in the tree.
     *
     * @return list<array<string, mixed>>
     */
    private static function pathTo(array $nodes, string $id): array
    {
        foreach ($nodes as $node) {
            if (($node['id'] ?? null) === $id) {
                return array($node);
            }

            $below = self::pathTo($node['childs'] ?? array(), $id);

            if ($below !== array()) {
                return array_merge(array($node), $below);
            }
        }

        return array();
    }

    /** One row per file, formatted — the template receives no raw values to format itself. */
    private static function rows(array $records, string $alias, string $base): array
    {
        $rows = array();

        foreach ($records as $record) {
            $values = is_array($record) ? $record : (array) $record;

            $id   = (string) ($values['id'] ?? '');
            $name = (string) ($values['name'] ?? '');
            $type = (string) ($values['type'] ?? '');

            $rows[] = array(
                'id'      => $id,
                'name'    => $name === '' ? self::EMPTY_CELL : $name,
                'type'    => $type === '' ? self::EMPTY_CELL : $type,
                'size'    => self::humanSize($values['size'] ?? null),
                'preview'  => self::preview($id, $name, $type, $alias),
                'original' => self::preview($id, $name, $type, null),
                'badge'    => self::badge($type),
                /*
                 * THE DETAIL ADDRESS IS BUILT HERE, like every other address of this view: a
                 * template that concatenates URLs is a second place that has to know the prefix.
                 * A row without a usable id gets `null` and the template leaves the name
                 * unlinked rather than pointing at the listing itself.
                 */
                'detailUrl' => $id === '' ? null : $base.rawurlencode($id),
            );
        }

        return $rows;
    }

    /**
     * The stored file's own address, whatever its type.
     *
     * UNLIKE `preview()` THIS DOES NOT GATE ON THE TYPE, and the difference is the whole point.
     * A size request for a non-image answers 500 (Schema-Vertrag 8.2), which is why the
     * derivative path asks about the type first — but the plain route serves every stored file
     * (8.1), so the detail page can state the address of a PDF exactly as it does of a JPEG.
     *
     * THE TRAILING SEGMENT IS COSMETIC, as it is for the derivative: the record is found by
     * `{id}` alone, the name only makes the address readable.
     */
    private static function original(string $id, string $name): string
    {
        $tail = $name === '' ? 'datei' : rawurlencode($name);

        return self::CORE_FILE_ROUTE.'/'.rawurlencode($id).'/'.$tail;
    }

    /**
     * One entry per configured alias, or an empty list when there can be none.
     *
     * NOTHING AT ALL FOR A FILE THAT IS NOT ONE OF THE THREE DERIVABLE TYPES, and the gate for
     * that is `preview()` and only `preview()`. The core answers a size request for a PDF with a
     * `FileNotFoundException` and so a 500 (Schema-Vertrag 8.2) — not asking is the whole point,
     * exactly as it is for the listing's thumbnail (ADR 0020).
     *
     * AN EARLIER VERSION REPEATED THE TYPE CHECK HERE, and the sabotage run of 003-003-0005
     * found it out: removing it changed nothing, because `preview()` answers `null` for such a
     * file anyway and the loop below skips that. Two guards for one rule mean neither can be
     * shown to work, so the second one is gone.
     *
     * NO `1x`/`2x` SEGMENT, AND THAT IS MEASURED RATHER THAN CHOSEN FOR TIDINESS. Both default
     * `ThumbnailSetting` rows carry `isResponsive = 0`, so no variant derivative is ever
     * produced for them: measured against the running harness, `s-pim_list/1x/…` **and**
     * `s-pim_list/2x/…` both answer `contentfly_general_filesize_not_found` with a 500. Whether
     * an installation has a responsive row cannot be found out from here (Schema-Vertrag L25), so
     * offering the two addresses would have put two reliably broken entries under every alias.
     * The form without the segment is the one ADR 0020 picked for the preview, for this reason.
     *
     * @param list<string> $aliases
     *
     * @return list<array{alias: string, url: string}>
     */
    private static function variants(string $id, string $name, string $type, array $aliases): array
    {
        $variants = array();

        foreach ($aliases as $alias) {
            $url = self::preview($id, $name, $type, $alias);

            if ($url !== null) {
                $variants[] = array('alias' => $alias, 'url' => $url);
            }
        }

        return $variants;
    }

    /** One value of a record as a plain string, or `''` for anything that is not one. */
    private static function text($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A point in time as something a person reads.
     *
     * A `datetime` DOES NOT ARRIVE AS A SCALAR. `toValueObject()` hands it over as an array of
     * `LOCAL`, `LOCAL_TIME` and `ISO8601` (`Types/DatetimeType.php`), and printing that in a
     * template is a runtime error in the place hardest to see coming — `ListController::cell()`
     * normalises the same shape at its own edge.
     */
    private static function moment($value): string
    {
        if (is_array($value)) {
            $local = $value['LOCAL'] ?? null;

            return is_scalar($local) ? (string) $local : self::EMPTY_CELL;
        }

        return is_scalar($value) && (string) $value !== '' ? (string) $value : self::EMPTY_CELL;
    }

    /**
     * The id of the folder a record lies in, or `null` when it lies outside the folders.
     *
     * IT TAKES BOTH SHAPES ON PURPOSE. A `ManyToOne` comes back from `toValueObject()` as a
     * nested object, but the nesting stops at `DB_NESTED_LEVELS` and then collapses to the id —
     * reading only one of the two would work until a project raises or lowers that setting.
     */
    private static function folderId(object $record): ?string
    {
        $folder = $record->folder ?? null;

        $id = is_object($folder) ? ($folder->id ?? null) : $folder;

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    /**
     * A byte count as something a person reads.
     *
     * Kept here rather than in a helper: it has one caller, and the package's rule is no
     * abstraction for single-use code.
     */
    private static function humanSize($bytes): string
    {
        if (!is_numeric($bytes)) {
            return self::EMPTY_CELL;
        }

        $bytes = (float) $bytes;

        foreach (array('B', 'KB', 'MB', 'GB') as $i => $unit) {
            if ($bytes < 1024 || $unit === 'GB') {
                return ($i === 0 ? (string) (int) $bytes : number_format($bytes, 1, ',', '.')).' '.$unit;
            }

            $bytes /= 1024;
        }

        return self::EMPTY_CELL;
    }

    /**
     * One address of this view.
     *
     * ONLY THE PARAMETERS THAT CARRY STATE ARE WRITTEN, and the defaults are left out — a root
     * address stays `…/files/` instead of `…/files/?folder=&page=1`, so the plain address and
     * the one a link produces are the same string.
     */
    private static function url(string $base, ?string $folder, int $page): string
    {
        $query = array();

        if ($folder !== null && $folder !== '') {
            $query[self::PARAM_FOLDER] = $folder;
        }

        if ($page > 1) {
            $query['page'] = $page;
        }

        return $query === array() ? $base : $base.'?'.http_build_query($query);
    }
}
