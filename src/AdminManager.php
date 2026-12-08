<?php

declare(strict_types=1);

namespace Areanet\ContentflyAdmin;

use Areanet\ContentflyAdmin\Asset\AssetUrl;
use Areanet\ContentflyAdmin\Asset\FontFaces;
use Areanet\ContentflyAdmin\Asset\TokenStyle;
use Areanet\ContentflyAdmin\Auth\AdminAuthenticator;
use Areanet\ContentflyAdmin\Auth\LoginScreen;
use Areanet\ContentflyAdmin\Auth\PermissionView;
use Areanet\ContentflyAdmin\Controller\AdminController;
use Areanet\ContentflyAdmin\Command\PublishAssetsCommand;
use Areanet\ContentflyAdmin\Controller\AssetController;
use Areanet\ContentflyAdmin\Controller\BulkController;
use Areanet\ContentflyAdmin\Controller\FileController;
use Areanet\ContentflyAdmin\Controller\FilePickerController;
use Areanet\ContentflyAdmin\Controller\FormController;
use Areanet\ContentflyAdmin\Controller\ListController;
use Areanet\ContentflyAdmin\Controller\OptionsController;
use Areanet\ContentflyAdmin\Controller\PageController;
use Areanet\ContentflyAdmin\Controller\RowActionController;
use Areanet\ContentflyAdmin\Controller\TreeController;
use Areanet\ContentflyAdmin\Page\PageRegistry;
use Areanet\ContentflyAdmin\Page\RowActionRegistry;
use Areanet\ContentflyAdmin\Schema\SchemaClient;
use Areanet\ContentflyAdmin\Schema\ShapingListener;
use Areanet\ContentflyAdmin\Schema\VersionGuard;
use Areanet\ContentflyAdmin\View\ColumnBuilder;
use Areanet\ContentflyAdmin\View\EntityView;
use Areanet\ContentflyAdmin\View\MenuBuilder;
use Areanet\ContentflyAdmin\View\RelationOptions;
use Areanet\ContentflyAdmin\View\TemplateRenderer;
use Areanet\ContentflyAdmin\View\WidgetRegistry;
use Areanet\ContentflyAdmin\View\WidgetResolver;
use Areanet\PIM\Classes\Kernel\ApplicationInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The admin package's entry point into a Contentfly project.
 *
 * A project registers it in `custom/app.php` and is done:
 *
 *     $app['adminManager'] = new \Areanet\ContentflyAdmin\AdminManager($app);
 *
 * WHY A MANAGER OF ITS OWN AND NOT A CORE PLUGIN: the core's plugin system builds the class
 * name from `Plugins\<Name>\<Class>Plugin` and resolves its paths into the project tree, not
 * into `vendor/`. A package installed by Composer cannot satisfy that, and the plugin API knows
 * nothing about routes or services anyway. Recorded with file and line in ADR 0001.
 *
 * ZERO CONFIGURATION IS A HARD RULE, not a convenience. The admin is meant for headless
 * Contentfly projects, and in those nobody adopts a UI that demands setup first. Every option
 * therefore has a default that produces a working admin, and that includes `entities`: left
 * empty it means *all* entities of the schema, never none.
 */
final class AdminManager
{
    /**
     * Where the manager puts itself so its own controllers can find it again.
     *
     * A project is free to name its container key — the example in the documentation says
     * `$app['adminManager']`, but nothing enforces it. The controllers must not depend on that
     * choice, and they cannot be handed the manager either: the core builds every controller
     * itself as `new $controllerName($app)`. Hence a fixed key of our own, namespaced so it
     * cannot collide with a project's.
     */
    public const CONTAINER_KEY = 'contentfly_admin.manager';

    /**
     * The options a project may pass, with the values that apply when it passes nothing.
     *
     * This array is also the whitelist — an unknown key is a typo, and a typo that is silently
     * ignored looks exactly like an option that does not work.
     *
     * THREE ENTRIES READ AS „NOTHING" HERE AND ARE NOT: `brand`, `fonts` and `tokens`. An empty
     * `brand` means the package's own mark and an absent `fonts` its own two typefaces — the
     * files are in `BRAND_FILES` and `FONT_FILES`, resolved by `getBrand()` and `getFonts()`,
     * because an address needs a prefix this array does not have yet. And the admin's colours
     * were never in this array at all; they are the token layer of `admin.css`, which `tokens`
     * overrides. Reading „no brand, no fonts, no colours" off these three empty arrays is the
     * one wrong conclusion this table invites.
     *
     * `fonts` IS THE ONE WHERE THE EMPTY ARRAY HERE AND AN EMPTY ARRAY FROM THE PROJECT MEAN
     * DIFFERENT THINGS, which is why the constructor notes whether the key was passed at all
     * before merging this array over it.
     */
    private const DEFAULTS = [
        'prefix'    => '/admin',
        'title'     => 'Contentfly Admin',
        'entities'  => [],
        'assetPath' => '',
        'thumbnailAlias' => 'pim_list',
        'thumbnailAliases' => [],
        'uploadAccept'   => '',
        'log'            => '',
        'pages'          => null,
        'rowActions'     => null,
        'widgets'        => null,
        'widgetRoot'     => '',
        'ui'             => [],
        'brand'          => [],
        'tokens'         => [],
        'fonts'          => [],
    ];

    /**
     * The keys the `brand` option may carry — whitelist and documentation, like `DEFAULTS`.
     *
     * NO COLOUR BELONGS HERE. Colours come from the token layer of `admin.css`, which a project
     * redeclares; a second way to the same effect would be the second answer to one question
     * (ADR 0043).
     *
     * `logoInverse` IS THE VERSION FOR THE DARK SIDEBAR (017-001-0001). Where only `logo` is
     * known, the package puts it on a light plate there, because a brand mark is usually drawn
     * for light surfaces and inventing an inverted version would mean altering a foreign mark.
     * Set, the sidebar takes the inverted version and drops the plate. The sign-in mask never
     * reads it: it has no dark surface to put a logo on.
     *
     * THE PACKAGE'S OWN DEFAULT CARRIES BOTH (000-007-0002), so the plate is not what an
     * unconfigured installation shows — the inverted mark is. The plate stays for the project
     * that brings one file only, which is still the common case for a foreign brand.
     */
    private const BRAND_KEYS = ['logo', 'logoInverse', 'favicon'];

    /**
     * The package's own brand files, per key of `BRAND_KEYS`, relative to the asset directory.
     *
     * THE PACKAGE SHIPS A BRAND, AND THAT IS THE POINT (000-007-0002). It is delivered by
     * AREA-NET, so an installation that configures nothing is meant to look finished rather
     * than unbranded. Until 1.3.0 `brand` defaulted to three empty strings and every
     * installation showed no mark at all — the mechanism was complete and the result was
     * nothing.
     *
     * THE ADDRESSES ARE NOT HERE, ONLY THE FILE NAMES, and that is the same timing argument the
     * presets carry: a URL needs `assetUrl()`, which needs the prefix, which the manager only
     * has once it exists. `getBrand()` resolves them.
     *
     * THE PNG BESIDE THE SVG IS NOT LISTED. `favicon-area-net.png` ships as the fallback for
     * Safari, but the layout prints exactly one `<link rel="icon">`; a project that wants the
     * PNG points `brand.favicon` at it.
     */
    private const BRAND_FILES = [
        'logo'        => 'brand/logo-area-net-dunkel.svg',
        'logoInverse' => 'brand/logo-area-net-weiss.svg',
        'favicon'     => 'brand/favicon-area-net.svg',
    ];

    /**
     * The package's own web fonts, in the shape `Asset\FontFaces` returns — `url` still a file
     * name, resolved by `getFonts()`.
     *
     * TWO FAMILIES, BECAUSE THE TOKEN LAYER NAMES TWO (000-007-0003). `--admin-font` is Inter
     * and `--admin-font-display` is Plus Jakarta Sans; without the files both would fall through
     * to the system stack behind them, which is a different interface rather than a broken one —
     * and precisely the state 1.3.0 shipped.
     *
     * ONLY THE WEIGHTS THE ADMIN USES. Inter comes as a variable font and covers 100–900 in one
     * file, so there is nothing to choose. Plus Jakarta Sans ships as the single 600 cut, which
     * is what `--admin-weight-bold` asks for at the three places that read the display font; a
     * second cut would be bytes on every page load for a weight no rule names.
     *
     * BOTH ARE SIL OPEN FONT LICENSE, which is what makes shipping them possible at all — the
     * licence texts sit beside the files in `public/brand/`.
     */
    private const FONT_FILES = [
        ['family' => 'Inter', 'url' => 'brand/inter-v20-latin-variable.woff2', 'weight' => '100 900', 'style' => 'normal'],
        ['family' => 'Plus Jakarta Sans', 'url' => 'brand/plus-jakarta-sans-v12-latin-600.woff2', 'weight' => '600', 'style' => 'normal'],
    ];

    /**
     * The settings one entity may state in the `ui` option — stage 3 of the shaping cascade.
     *
     * Whitelist and documentation in one, the same double duty `DEFAULTS` does for the options
     * themselves. The names come from concept section 8 and are deliberately kept, the clash
     * included: this `widgets` shares its name with the option `widgets`, because the option
     * *provides* an element while this setting *chooses* one (ADR 0031).
     */
    private const UI_KEYS = ['label', 'list', 'tabs', 'widgets', 'hints'];

    /**
     * Path segments the project's `.htaccess` answers with 403.
     *
     * The static asset copy has to land somewhere a client may actually fetch, and these are
     * the names where it could not. Checked when the option is set rather than when the command
     * runs, so a project learns about it at the one moment it is looking at the option.
     */
    private const BLOCKED_ASSET_SEGMENTS = ['bin', 'custom', 'lib', 'vendor', 'plugins', 'tools', 'tests', 'data'];

    /**
     * Path segments the core mounts itself in `bootstrap-web.php`.
     *
     * The admin's routes are collected before the core's, so an admin mounted on one of these
     * would swallow the API of the very project it administers — and it would do so silently,
     * because nothing in the core objects to a second mount on the same path.
     */
    private const RESERVED_PREFIXES = ['api', 'auth', 'file', 'system'];

    private ApplicationInterface $app;

    private string $prefix;

    private string $title;

    /** @var list<string> The configured whitelist; empty means "every entity of the schema". */
    private array $entities;

    /** URL path of the static asset copy; empty means "serve through the route". */
    private string $assetPath;

    /** Alias of the `PIM\ThumbnailSetting` row the file manager's previews are built from. */
    private string $thumbnailAlias;

    /** @var list<string> Aliases the file's own page lists; empty means it lists none. */
    private array $thumbnailAliases;

    /** `accept` value the upload offers the browser; empty means no pre-check at all. */
    private string $uploadAccept;

    /** Where failed core calls are appended, or `''` when logging is off. */
    private string $log;

    /** What a project registers its own admin pages in, or `null` when it registers none. */
    private ?\Closure $pages;

    /** What a project registers its own record actions in, or `null` when it registers none. */
    private ?\Closure $rowActions;

    /** What a project registers its own field widgets in, or `null` when it registers none. */
    private ?\Closure $widgets;

    /** Directory holding the project's own widget fragments; empty means it has none. */
    private string $widgetRoot;

    /**
     * @var array<string,array<string,mixed>> Stage 3 of the shaping cascade, keyed by entity
     *      name; empty means the project states nothing and stages 2 and 1 decide alone.
     */
    private array $ui;

    /** @var list<array{family: string, url: string, weight: string, style: string}> The project's web fonts. */
    private array $fonts;

    /** @var bool whether the project passed the `fonts` option — see the constructor */
    private bool $fontsPassed;

    /** @var array<string,string> only the keys the project passed — see `validateBrand()` */
    private array $brand;

    /** @var array<string,string> */
    private array $tokens;

    /**
     * @param array<string,mixed> $options See self::DEFAULTS for the accepted keys.
     *
     * @throws \InvalidArgumentException on an unknown option or an unusable prefix
     */
    public function __construct(ApplicationInterface $app, array $options = [])
    {
        $unknown = array_diff(array_keys($options), array_keys(self::DEFAULTS));
        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown option(s) for the AdminManager: %s. Known are: %s.',
                implode(', ', $unknown),
                implode(', ', array_keys(self::DEFAULTS))
            ));
        }

        /*
         * WHETHER THE PROJECT MENTIONED `fonts` AT ALL — read here, because the merge on the
         * next line makes that unanswerable: `DEFAULTS` carries `[]` and so does a project
         * that passed `[]` on purpose.
         *
         * THE TWO MEAN DIFFERENT THINGS SINCE 000-007-0003. Not mentioned: the package's own
         * two families. `'fonts' => []`: none at all, which is what a project needs to say when
         * it takes `presets/contentfly.php` and wants the system stack back. `brand` needs no
         * such flag — there an empty value per key already says it.
         */
        $this->fontsPassed = array_key_exists('fonts', $options);

        $options = array_merge(self::DEFAULTS, $options);

        $this->app       = $app;
        $this->prefix    = self::validatePrefix($options['prefix']);
        $this->title     = self::validateTitle($options['title']);
        $this->entities  = self::validateEntities($options['entities']);
        $this->assetPath = self::validateAssetPath($options['assetPath'], $this->prefix);
        $this->thumbnailAlias   = self::validateThumbnailAlias($options['thumbnailAlias']);
        $this->thumbnailAliases = self::validateThumbnailAliases($options['thumbnailAliases']);
        $this->uploadAccept     = self::validateUploadAccept($options['uploadAccept']);
        $this->log              = self::validateLog($options['log']);
        $this->pages            = self::validatePages($options['pages']);
        $this->rowActions       = self::validateRowActions($options['rowActions']);
        $this->widgets          = self::validateWidgets($options['widgets']);
        $this->widgetRoot       = self::validateWidgetRoot($options['widgetRoot']);
        $this->ui               = self::validateUi($options['ui']);
        $this->brand            = self::validateBrand($options['brand']);
        /*
         * THE TOKEN LIST BELONGS TO THE STYLESHEET, so the check lives with it in
         * `Asset\TokenStyle` — but it runs here, in the one moment a project looks at the
         * option (ADR 0044).
         */
        $this->tokens           = TokenStyle::validate($options['tokens']);
        $this->fonts            = FontFaces::validate($options['fonts']);

        $this->registerServices();
        $this->registerPages();
        $this->registerRowActions();
        $this->mountRoutes();
        $this->registerAuthBridge();
        $this->registerLoginRedirect();
        $this->registerFailureHandler();
        $this->registerCommands();
        $this->registerSchemaListener();
    }

    /**
     * Builds the project's page registry — eagerly, which is the one place this class reads
     * something while `custom/app.php` runs.
     *
     * IT CANNOT BE A LAZY FACTORY LIKE THE WIDGET REGISTRY. A widget is needed when a field
     * renders, long after the request began; a route that does not exist before `bindRoutes()`
     * is not a route at all. `mountRoutes()` runs next and needs the list, so the list has to
     * exist now.
     *
     * THE PROMISE IS NARROWED, NOT BROKEN, and ADR 0028 §2 says so in as many words. Nothing
     * here scans a directory, reads the schema, touches the database or asks for the request —
     * only the classes the project named by hand are autoloaded, and `Foo::class` is a
     * compile-time constant that loads nothing by itself. The reflection in `PageRegistry` is
     * what loads them. That is why a page class has to be free of side effects at load time: it
     * is loaded in every console run and in `appcms:install` too.
     *
     * A PLAIN VALUE IN THE CONTAINER, not a closure, because a closure would be a lazy factory
     * (`registerServices()`) and the whole point here is that it has already run.
     */
    private function registerPages(): void
    {
        $registry = new PageRegistry();

        if ($this->pages !== null) {
            ($this->pages)($registry);
        }

        $registry->seal();

        $this->app[PageRegistry::CONTAINER_KEY] = $registry;
    }

    /**
     * Builds the project's row-action registry — eagerly, for the reason `registerPages()` gives.
     *
     * The same narrowing of the filesystem promise applies and is not restated here: nothing
     * scans a directory or reads schema, database or request, and only the classes the project
     * named by hand are autoloaded (ADR 0028 §2). A row-action class therefore has to be free of
     * side effects at load time, exactly as a page class is.
     */
    private function registerRowActions(): void
    {
        $registry = new RowActionRegistry();

        if ($this->rowActions !== null) {
            ($this->rowActions)($registry);
        }

        $registry->seal();

        $this->app[RowActionRegistry::CONTAINER_KEY] = $registry;
    }

    /**
     * Puts the admin's services into the container.
     *
     * EVERY ONE OF THEM IS REGISTERED, NONE OF THEM IS READ. This runs while `custom/app.php`
     * does, which is before `bindRoutes()` and long before a request exists — and it runs in
     * every console run and install too. A closure counts as a lazy factory in
     * `Kernel\Container`, so the `SchemaClient` is built on first access and not here; nothing
     * in this method touches the schema, the database or the request.
     */
    private function registerServices(): void
    {
        $this->app[self::CONTAINER_KEY] = $this;

        $ui = $this->ui;

        $this->app[SchemaClient::CONTAINER_KEY] = static function ($app) use ($ui): SchemaClient {
            return new SchemaClient($app, $ui);
        };

        $this->app[VersionGuard::CONTAINER_KEY] = static function (): VersionGuard {
            return new VersionGuard();
        };

        $log = $this->log;

        $this->app[CoreLog::CONTAINER_KEY] = static function () use ($log): CoreLog {
            return new CoreLog($log);
        };

        $this->app[PermissionView::CONTAINER_KEY] = static function ($app): PermissionView {
            return new PermissionView($app, $app[SchemaClient::CONTAINER_KEY]);
        };

        $prefix = $this->prefix;

        $this->app[AdminAuthenticator::CONTAINER_KEY] = static function ($app) use ($prefix): AdminAuthenticator {
            return new AdminAuthenticator($app, $prefix);
        };

        $widgetRoot = $this->widgetRoot;

        $this->app[TemplateRenderer::CONTAINER_KEY] = static function () use ($widgetRoot): TemplateRenderer {
            return new TemplateRenderer(null, $widgetRoot !== '' ? $widgetRoot : null);
        };

        $this->app[LoginScreen::CONTAINER_KEY] = static function ($app): LoginScreen {
            return new LoginScreen(
                $app[self::CONTAINER_KEY],
                $app[TemplateRenderer::CONTAINER_KEY]
            );
        };

        $this->app[MenuBuilder::CONTAINER_KEY] = static function ($app): MenuBuilder {
            /*
             * `EntityView` ANSWERS WHETHER AN ENTITY IS A TREE (story 004-001). The factories
             * are lazy, so naming it here constructs objects and reads no schema — the menu
             * still touches nothing until `build()` is called.
             *
             * `PageRegistry` IS ALREADY BUILT at this point and is a plain value, not a factory
             * (`registerPages()`): it had to be filled before the routes were mounted. Reading
             * it here therefore costs nothing either — the list exists, the menu only asks for
             * it when it is built.
             *
             * `request_stack` IS THE CORE'S OWN SERVICE and the way it prescribes to reach the
             * current request (story 016-002: the menu marks the entry being looked at). The
             * stack is a container, not the request — handing it over reads nothing and works
             * in a console run too, where it simply holds none.
             */
            return new MenuBuilder(
                $app[self::CONTAINER_KEY],
                $app[PermissionView::CONTAINER_KEY],
                $app[EntityView::CONTAINER_KEY],
                $app[PageRegistry::CONTAINER_KEY],
                $app['request_stack']
            );
        };

        $this->app[ColumnBuilder::CONTAINER_KEY] = static function ($app): ColumnBuilder {
            return new ColumnBuilder($app[SchemaClient::CONTAINER_KEY]);
        };

        $this->app[EntityView::CONTAINER_KEY] = static function ($app): EntityView {
            return new EntityView(
                $app[SchemaClient::CONTAINER_KEY],
                $app[ColumnBuilder::CONTAINER_KEY],
                $app[WidgetResolver::CONTAINER_KEY]
            );
        };

        $this->app[RelationOptions::CONTAINER_KEY] = static function ($app): RelationOptions {
            return new RelationOptions($app);
        };

        $widgets = $this->widgets;

        $this->app[WidgetRegistry::CONTAINER_KEY] = static function () use ($widgets, $ui): WidgetRegistry {
            /*
             * THE PROJECT'S CALLBACK RUNS HERE, NOT IN THE CONSTRUCTOR, and that is what keeps the
             * promise of this method intact: nothing is read while `custom/app.php` runs, so a
             * console run and an install still touch no widget code at all. The window is kept all
             * the same, because the callback was handed over inside that window and can therefore
             * not be missed; what follows it is the seal, which turns a later registration from a
             * coin toss into a message (ADR 0027).
             */
            $registry = new WidgetRegistry();

            if ($widgets !== null) {
                $widgets($registry);
            }

            /*
             * STAGE 3 REGISTERS LAST, AND THAT IS THE PRECEDENCE. `ui[<entity>]['widgets']` is
             * routed through the registry rather than merged into the schema, because the
             * registry is the seam `WidgetResolver::resolve()` already asks — so the choice takes
             * effect with no change to the resolver, it validates against the key space of
             * ADR 0027 §3 for free, and `EntityView` reads it as an override and therefore lets
             * it beat the `rte` attribute (ADR 0027 §4), exactly as the cascade says it should.
             *
             * It runs AFTER the project's callback because `registerField()` overwrites: should a
             * project state the same field in both places, the declarative file wins, which is
             * the order ADR 0031 fixes for everything else too. Still inside the window — the
             * seal comes next.
             */
            foreach ($ui as $entity => $stated) {
                foreach ($stated['widgets'] ?? array() as $property => $widget) {
                    $registry->registerField($entity, (string) $property, $widget);
                }
            }

            $registry->seal();

            return $registry;
        };

        $this->app[WidgetResolver::CONTAINER_KEY] = static function ($app): WidgetResolver {
            return new WidgetResolver($app[WidgetRegistry::CONTAINER_KEY]);
        };
    }

    /**
     * Hangs the cookie-to-header translation in front of every request.
     *
     * THE ADMIN'S SESSION IS A COOKIE AND THE CORE DOES NOT READ COOKIES — it looks in five
     * places, none of them one (`Classes/Security/TokenSources.php`). Something has to carry the
     * token across, and this hook is it: `$app->before()` runs on `kernel.request` and for the
     * main request only, while the core's route guard runs later, on `kernel.controller`. The
     * header is therefore set before anything checks for it. ADR 0009.
     *
     * THE HOOK IS REGISTERED GLOBALLY AND ACTS NARROWLY. It has to be global — there is no
     * per-mount `before` in this core that runs early enough — so the limit to the admin's own
     * prefix lives in `AdminAuthenticator::applyTokenHeader()`, together with the reason it
     * matters. Registering it costs nothing before a request exists: `Application::on()` only
     * extends the `dispatcher` factory while the app is unbooted, so no container key is resolved
     * here, which is the same promise `registerServices()` makes.
     */
    private function registerAuthBridge(): void
    {
        $this->app->before(static function ($request, $app): void {
            $app[AdminAuthenticator::CONTAINER_KEY]->applyTokenHeader($request);
        });
    }

    /**
     * Turns the core's refusal of an unauthenticated admin request into the login mask.
     *
     * WHY AN ERROR HANDLER AND NOT THE `before` HOOK NEXT DOOR. The hook was the obvious place
     * and is the wrong one, for two reasons that only show up when you look at what is mounted
     * inside the prefix. First, the asset routes live on `$prefix.'/_asset'` — inside the admin's
     * own scope — so a hook that redirected every unauthenticated request in scope would redirect
     * the stylesheet and the ES modules of the very mask it was sending people to, and the mask
     * would arrive naked. Second, a cookie that merely *exists* says nothing: the token in it
     * expires, and `AdminAuthenticator::hasSession()` cannot tell a live session from a dead one
     * without asking the core. An expired session would sail past the hook straight into the raw
     * refusal. The exception, on the other hand, is thrown in exactly both cases and in no other,
     * because `login` and the asset routes are mounted `isSecure = false` and never produce it.
     *
     * THE EXCEPTION CLASS IS THE TEST, NOT THE STATUS CODE. `AccessDeniedHttpException` reports
     * HTTP **403**; the 401 the core means sits in the exception's *code* and is only read on its
     * JSON path. A handler keyed on status 401 would never fire — and would look like a handler
     * that works, because the raw refusal it failed to replace is what you saw before it existed.
     *
     * THE PRIORITY IS WHAT PUTS THIS IN FRONT. `Application::error()` defaults to `-8` and the
     * core registers its own handler on that default; the first handler to set a response wins.
     * Anything above `-8` therefore runs first, and returning `null` for everything that is not
     * an admin access refusal hands those back to the core's handler untouched — including the
     * debug page, which stays exactly as it was for every other error.
     */
    private function registerLoginRedirect(): void
    {
        $app    = $this->app;
        $prefix = $this->prefix;

        $this->app->error(static function (\Throwable $error, $request) use ($app, $prefix) {
            if (!$error instanceof AccessDeniedHttpException) {
                return null;
            }

            $path = $request->getPathInfo();

            if ($path !== $prefix && !str_starts_with($path, $prefix.'/')) {
                return null;
            }

            $response = self::isTurboSubmit($request)
                ? self::sessionExpiredStream($prefix)
                : new RedirectResponse($prefix.'/login');

            /*
             * A DEAD COOKIE IS CLEARED ON THE WAY OUT. It is the only thing that distinguishes
             * "never signed in" from "session ran out", and leaving it in place means the browser
             * keeps presenting a token the core has already rejected on every later request.
             *
             * IT IS CLEARED ON BOTH ANSWERS. The stream below does not navigate, so the page the
             * editor keeps looking at is one the dead token would otherwise keep riding along
             * with — the very situation this clearing exists for.
             */
            $authenticator = $app[AdminAuthenticator::CONTAINER_KEY];

            if ($authenticator->hasSession($request)) {
                return $authenticator->withoutSessionCookie($response, $request);
            }

            return $response;
        }, 0);
    }

    /**
     * Whether this request is a Turbo form submission rather than a page visit.
     *
     * THE ACCEPT HEADER IS THE TEST, AND IT IS TURBO'S OWN. Turbo sends
     * `text/vnd.turbo-stream.html` in `Accept` for a form submission and leaves it out of a
     * plain visit, so the distinction comes from the request itself — not from a new option and
     * not from a field the package would have to add to every form.
     *
     * THE METHOD IS CHECKED TOO. A Turbo *visit* can carry the same header when it was started
     * with `data-turbo-stream`; what matters here is a submission that carries data worth
     * keeping, and a `GET` carries none.
     */
    private static function isTurboSubmit($request): bool
    {
        if ($request->getMethod() === 'GET' || $request->getMethod() === 'HEAD') {
            return false;
        }

        return str_contains((string) $request->headers->get('Accept', ''), 'text/vnd.turbo-stream.html');
    }

    /**
     * The answer to a submission whose session died on the way: a message, and no navigation.
     *
     * WHY THIS KEEPS THE EDITOR'S TYPING, AND NOTHING ELSE COULD. The controller never runs —
     * the core refuses in `RouteSecurityListener` on `kernel.request` — so there is nobody left
     * who could re-render the form the way `FormController::reject()` does for a validation
     * error. What this does instead is *not navigate*: a Turbo Stream is applied to the current
     * page, so the DOM with everything typed into it simply stays. The values are kept by
     * leaving them alone, not by sending them back.
     *
     * 422 AND NOT 401 OR 302. Turbo treats a redirect as a navigation, which is exactly the
     * navigation that would throw the form away. 422 is the status the package already uses for
     * a refused submission (`FormController::reject()`), so the two refusals answer alike.
     *
     * THE LINK OPENS IN A NEW TAB on purpose. Signing in *here* would navigate and undo the
     * whole point; the editor signs in beside the form and presses save again.
     */
    private static function sessionExpiredStream(string $prefix): Response
    {
        $login = htmlspecialchars($prefix.'/login', ENT_QUOTES, 'UTF-8');

        $html = '<turbo-stream action="replace" target="admin-notice"><template>'
            .'<div id="admin-notice" aria-live="polite">'
            .'<p class="admin-notice admin-message admin-message--problem" role="alert">'
            .'Deine Anmeldung ist abgelaufen — <strong>es wurde nichts gespeichert</strong>. '
            .'Deine Eingaben stehen noch hier. '
            .'<a href="'.$login.'" target="_blank" rel="noopener">Melde dich in einem neuen '
            .'Tab erneut an</a> und speichere danach noch einmal.'
            .'</p>'
            .'</div>'
            .'</template></turbo-stream>';

        return new Response($html, 422, array(
            'Content-Type' => 'text/vnd.turbo-stream.html; charset=UTF-8',
        ));
    }

    /**
     * The last word on an admin route: anything nobody wrote a branch for becomes a named answer.
     *
     * WHY A KERNEL HANDLER AND NOT A CATCH AT EVERY READ. Story 007-001-0001 tried the other way
     * and measured why it cannot work: taking the database away from the harness produced the
     * core's debug page with a full stack trace and **no frame of this package in it at all**.
     * The core authenticates in `RouteSecurityListener` on `kernel.request`, and `TokenHandler`
     * reaches the database there — before any controller of ours runs, so before `guard()` and
     * long before any `getList()`. A `try` around a read can only catch what a read reaches.
     *
     * IT SITS BELOW `registerLoginRedirect()` ON PURPOSE. That handler runs at priority 0 and
     * answers the one case it recognises; this one runs after it and before the core's own
     * (`-8`), so an access refusal still becomes the login mask and everything else lands here.
     *
     * AN `HttpExceptionInterface` IS LEFT ALONE. A 404 from a hand-edited URL and a 403 from a
     * missing right are *deliberate* answers somebody wrote; dressing them up as "the core
     * failed" would make a working refusal look like an outage.
     *
     * A FRAGMENT GETS THE STATUS AND NO BODY, the same reasoning
     * `GuardsPermissions::accessDeniedBare()` records: its callers are read by JavaScript or
     * followed by a redirect, so an HTML page would be parsed as data or thrown away.
     *
     * NO TWIG, EVER, HERE. The layout reads the schema through `MenuBuilder`, and what reaches
     * this handler may well *be* the schema failing — rendering the report through the stack
     * that just broke is how a handler fails a second time while describing the first.
     */
    private function registerFailureHandler(): void
    {
        $app    = $this->app;
        $prefix = $this->prefix;

        $this->app->error(static function (\Throwable $error, $request) use ($app, $prefix) {
            if ($error instanceof HttpExceptionInterface) {
                return null;
            }

            $path = $request->getPathInfo();

            if ($path !== $prefix && !str_starts_with($path, $prefix.'/')) {
                return null;
            }

            $app[CoreLog::CONTAINER_KEY]->unexpected($path, $error);

            if ($request->request->get('_format') === 'json' || $request->isXmlHttpRequest()) {
                return new Response('', 500);
            }

            $heading = 'Contentfly Admin konnte die Seite nicht laden';
            $message = 'Der Vorgang ist an einer Stelle gescheitert, die nicht vorgesehen war. '
                .'Es wurde nichts gespeichert. Melde dich bei einer Administratorin oder einem '
                .'Administrator — der technische Grund steht im Server-Log.';

            $html = '<!doctype html>'
                .'<html lang="de"><head><meta charset="utf-8">'
                .'<title>'.htmlspecialchars($heading, ENT_QUOTES, 'UTF-8').'</title></head>'
                .'<body><h1>'.htmlspecialchars($heading, ENT_QUOTES, 'UTF-8').'</h1>'
                .'<p>'.htmlspecialchars($message, ENT_QUOTES, 'UTF-8').'</p></body></html>';

            return new Response($html, 500, array('Content-Type' => 'text/html; charset=UTF-8'));
        }, -1);
    }

    /**
     * Registers the admin's routes with the core's route manager.
     *
     * CALLED FROM THE CONSTRUCTOR, because that is the whole contract a project gets: it writes
     * one `new AdminManager($app)` into `custom/app.php` and is done. A separate `mount()` call
     * would be one more line every project has to remember, and forgetting it would produce an
     * admin that silently is not there.
     *
     * THE MOMENT IS THE POINT. `custom/app.php` is required in `bootstrap.php` immediately
     * before `$app['routeManager']->bindRoutes()`, so the routes are collected in time. Reading
     * `$app['routeManager']` here resolves that key — unavoidable, since mounting is the job,
     * and harmless, because the bootstrap reads it on the next line anyway.
     *
     * The route name is the empty string so the path stays the mount path itself: the core
     * prepends a slash to every route name, which is what makes `/admin/` — with the trailing
     * slash — the canonical address. `/admin` without it matches no route at all, and the
     * core's catch-all for CORS preflights then matches the path but not the method: the
     * router reports MethodNotAllowed and the answer is 405, never 404. That is the core's
     * documented behaviour for every unmatched path, not something the admin introduces
     * (`bootstrap-web.php`, the OPTIONS catch-all); with debug output switched on, as in the
     * harness, it surfaces as an error page with a stack trace instead.
     *
     * The action name is passed explicitly because the core would otherwise derive it from the
     * empty route name and look for a method called `Action`.
     *
     * THREE ROUTES ON ONE MOUNT, not three mounts. A mount binds one controller class and
     * `RouteManager` keys its providers by mount path, but the routes *inside* one provider are
     * keyed by their own name — so `login` and `logout` fit next to the index route and come out
     * as `/admin/login` and `/admin/logout`. Mounting them separately would have been the other
     * way to get a second controller class, at the price of their paths: a mount's own route is
     * the empty name, so `/admin/login` would have become `/admin/login/`, with the bare form
     * answering 405. The actions here stay thin on purpose — the work is in `AdminAuthenticator`
     * and `LoginScreen`, which is where ADR 0009 and ADR 0010 put it.
     *
     * `login` IS `match()` AND HAS TO BE. It answers a GET with the mask and a POST with the
     * result of submitting it, and those cannot be two registrations: keying by route name means
     * a `get('login', …)` written next to a `post('login', …)` would not add a route, it would
     * overwrite the one already there — silently, since nothing in the core objects. `match()` is
     * the core's own answer for this, a route without a method restriction, and the branch then
     * sits in `loginAction()`.
     *
     * THE SECOND ARGUMENT IS `isSecure`, and the three values are each deliberate. The index is
     * `true` as of story 002-001: until then `/admin/` was open to anyone who knew the path, and
     * the flag is what hangs the core's five-source token check in front of it. `login` is
     * `false` because a login route that demands a login cannot be reached. `logout` is `true`,
     * and that is not symmetry — `logoutAction` in the core acts on `auth.token`/`auth.user`,
     * which only the guard of a **main** request sets; from an unsecured route it would answer
     * 200 and delete nothing.
     */
    private function mountRoutes(): void
    {
        $this->app['routeManager']
            ->mount($this->prefix, AdminController::class)
            ->get('', true, 'indexAction')
            ->match('login', false, 'loginAction')
            ->get('logout', true, 'logoutAction');

        /*
         * THE ASSETS GET A MOUNT OF THEIR OWN, and it has to be that way: a mount binds exactly
         * one controller class, and `RouteManager` keys its providers by mount path — a second
         * `mount($this->prefix, …)` would not add anything, it would replace the admin.
         *
         * The one cost is that `CustomControllerProvider::connect()` registers the core's global
         * `before`/`after` middleware once more. That is not a new condition the admin
         * introduces: the core mounts four providers of its own in `bootstrap-web.php` and every
         * one of them does the same, so the middleware is already registered several times over.
         *
         * THREE ROUTES OF FIXED DEPTH instead of one catch-all, because a placeholder in this
         * core matches a single segment and nothing reachable from a package can widen it
         * (ADR 0007). Three depths cover `admin.css` and `controllers/hello_controller.js`; a
         * deeper tree needs a fourth line here, which is the trade-off that decision accepted.
         *
         * `false` is the `isSecure` flag — assets are served without a login on purpose, see
         * `AssetController`.
         */
        /*
         * THE LIST GETS A MOUNT OF ITS OWN, for the same reason the assets do — one mount binds
         * one controller class. Why the address is `/<prefix>/list/<Entity>` and not
         * `/<prefix>/<Entity>` is ADR 0012: the prefix already carries `login` and `logout`, and
         * extension stage 3a will put project pages beside them. A flat entity namespace would
         * have those compete with entity names, and the loser is whichever was registered second.
         *
         * `isSecure = true`: the list reads records, and `Api::getList()` asks
         * `Permission::isReadable()` about `auth.user`, which only a guarded request sets.
         */
        $this->app['routeManager']
            ->mount($this->prefix.'/list', ListController::class)
            ->get('{entity}', true, 'listAction');

        /*
         * THE FORM GETS A MOUNT OF ITS OWN, like the list and for the same reason — one mount
         * binds one controller class. Its own path segment under the prefix is ADR 0012.
         *
         * TWO ROUTES BECAUSE `{id?}` DOES NOT EXIST HERE. `mount()` hands back the provider for
         * chaining and never the `RouteEntry`, so nothing reachable from a package can declare a
         * placeholder optional or give it a default. `AssetController` below solves its three
         * depths the same way.
         *
         * `match()` AND NOT `get()`, although story 002-006-0002 only answers GET: routes within
         * one provider are keyed by their own name, so a `post()` written next to a `get()` on
         * the same path would replace it instead of adding to it — silently. The POST branch of
         * story 002-006-0004 therefore goes inside `formAction()`, not into a second line here.
         *
         * `isSecure = true`: the form reads a record and will write one, and both
         * `Api::getSingle()` and the sub-request of ADR 0014 need the `auth.user` that only a
         * guarded main request sets.
         */
        $this->app['routeManager']
            ->mount($this->prefix.'/form', FormController::class)
            ->match('{entity}', true, 'formAction')
            ->match('{entity}/{id}', true, 'formAction');

        /*
         * THE OPTIONS SEARCH GETS A MOUNT OF ITS OWN, like the list and the form. The address is
         * `<entity>/<property>` and carries no entity class, no group and no label — all three
         * are derived from the schema inside the controller, so this cannot be used as a general
         * query interface (002-007-0007).
         *
         * `isSecure = true`: the search reads records through `Api::getList()`, which asks
         * `Permission::isReadable()` about `auth.user`.
         */
        $this->app['routeManager']
            ->mount($this->prefix.'/options', OptionsController::class)
            ->get('{entity}/{property}', true, 'optionsAction');

        /*
         * THE IMAGE PICKER GETS A MOUNT OF ITS OWN, and that is the decision of ADR 0023 rather
         * than a third route on `/files`. It stands here, next to the options search, because it
         * is the same kind of thing: a JSON data source for one field of the form, whose only
         * caller is a Stimulus controller. The file manager's own mount below renders pages a
         * person reads; `detailAction` belongs there, a selection list does not.
         *
         * NO ENTITY PLACEHOLDER, unlike the options search: this works against `PIM\File` and
         * `PIM\Folder` alone, so the names are constants in the controller (ADR 0005 still has
         * the whitelist checked there).
         *
         * `get()` AND NOT `match()`: this route only reads. The `match()` of the list, the bulk
         * actions and the file manager exists because a `post()` beside a `get()` on the same
         * path would replace it — there is no POST here to collide with.
         *
         * `isSecure = true`: reading files goes through `Api::getList()`, which asks
         * `Permission::isReadable()` about the `auth.user` that only a guarded main request sets.
         */
        $this->app['routeManager']
            ->mount($this->prefix.'/filepicker', FilePickerController::class)
            ->get('', true, 'pickerAction');

        /*
         * THE SAMMELAKTIONEN GET A MOUNT OF THEIR OWN, like everything else under the prefix —
         * one mount binds one controller class. The segment is ADR 0012 again.
         *
         * `match()` AND NOT `post()`, for the reason the form states: routes within one provider
         * are keyed by their path, so a `post()` beside a `get()` on the same path would replace
         * it instead of adding to it. `BulkController` therefore checks the method itself and
         * sends a GET back to the list — which is where somebody reloading after an action
         * wanted to be anyway.
         *
         * `isSecure = true`: the actions write through sub-requests to `/api/delete` and
         * `/api/multiupdate`, and both run the core's permission check against the `auth.user`
         * that only a guarded main request sets.
         */
        $this->app['routeManager']
            ->mount($this->prefix.'/bulk', BulkController::class)
            ->match('{entity}', true, 'bulkAction');

        /*
         * THE FILE MANAGER GETS A MOUNT OF ITS OWN, like everything else under the prefix — one
         * mount binds one controller class. Its own path segment is ADR 0012, applied by
         * ADR 0020.
         *
         * NO ENTITY PLACEHOLDER, unlike the five mounts above. The file manager is not a
         * schema-driven view: it works against `PIM\File` and `PIM\Folder` and nothing else,
         * so the names are constants in `FileController` rather than a segment somebody could
         * put another entity into. The whitelist is still checked there (ADR 0005).
         *
         * NO FOLDER PLACEHOLDER EITHER, and that is the decision of ADR 0020: a placeholder
         * matches a single segment (ADR 0007), so a folder tree of arbitrary depth is not
         * addressable through the path. The folder travels in the query string, the way the
         * list carries its state (ADR 0018).
         *
         * `match()` AND NOT `get()`, for the reason the form and the bulk actions state: routes
         * within one provider are keyed by their path, so a `post()` written next to a `get()`
         * on the same path would replace it instead of adding to it — silently. Renaming,
         * moving and deleting arrive in story 003-001-0005 and must not take this route away.
         *
         * `isSecure = true`: reading files goes through `Api::getList()`, which asks
         * `Permission::isReadable()` about the `auth.user` that only a guarded main request
         * sets.
         */
        /*
         * THE DETAIL VIEW IS A SECOND ROUTE ON THIS MOUNT, not a mount of its own (ADR 0022).
         * `RouteManager` keys its providers by mount path, so a second
         * `mount($this->prefix.'/files', …)` would replace `FileController` instead of adding to
         * it — silently, which is the failure ADR 0020 already paid for once.
         *
         * `match()` LIKE THE LISTING ABOVE: routes within one provider are keyed by their path,
         * so a `post()` written beside a `get()` on the same path would replace it. The metadata
         * form of story 003-003-0004 posts back to this address.
         *
         * `{id}` MATCHES ANY SINGLE SEGMENT, placeholders cannot be typed here (ADR 0007), so
         * `detailAction()` answers 404 for a value that is not a record id.
         */
        $this->app['routeManager']
            ->mount($this->prefix.'/files', FileController::class)
            ->match('', true, 'filesAction')
            ->match('{id}', true, 'detailAction');

        /*
         * THE TREE GETS A MOUNT OF ITS OWN — the ninth, and for the same reason as the eight
         * before it: one mount binds one controller class (ADR 0012). A `BaseTree` entity is
         * addressed as `/<prefix>/tree/<Entity>`, the same shape the list uses, so `MenuBuilder`
         * only exchanges the segment (ADR 0025).
         *
         * `match()` AND NOT `get()`, although nothing posts here yet. Routes within one provider
         * are keyed by their path, so the delete action of story 004-001-0005 would replace this
         * reading route instead of adding to it — silently. That is the failure the file manager
         * paid for once; it is cheaper to open the route for both verbs now than to debug a
         * vanished page later.
         *
         * `isSecure = true`: the tree is read with `Api::getTree2()`, which asks
         * `Permission::isReadable()` about the `auth.user` that only a guarded request sets —
         * and which *raises* when the answer is no, which is why `TreeController` checks the
         * permission before it calls.
         */
        $this->app['routeManager']
            ->mount($this->prefix.'/tree', TreeController::class)
            ->match('{entity}', true, 'treeAction');

        $this->app['routeManager']
            ->mount($this->prefix.'/_asset', AssetController::class)
            ->get('{version}/{file}', false, 'serveAction')
            ->get('{version}/{dir}/{file}', false, 'serveAction')
            ->get('{version}/{dir}/{sub}/{file}', false, 'serveAction');

        /*
         * THE PROJECT'S PAGES, ONE MOUNT EACH — stage 3a (ADR 0028).
         *
         * One mount per page and not one shared mount for all of them, because `RouteManager`
         * keys its providers by mount path: a second `mount()` on the same path replaces the
         * first silently. `Page\PageRegistry` has already refused two pages on one address, so
         * what is left here cannot collide — including with the admin's own mounts above, whose
         * segments the registry reserves.
         *
         * `isSecure = true` for every route of a page, the page route included. A page without a
         * `permission` is open to every signed-in editor, never to everyone: the flag is what
         * hangs the core's token check in front of it, and `$this->api` needs the `auth.user`
         * that only a guarded main request sets.
         *
         * THE ROUTE NAME OF THE PAGE ITSELF IS THE EMPTY STRING, which is what puts the page on
         * the mount path — the same thing the index page does. The address therefore carries a
         * trailing slash, exactly as `/<prefix>/` does, and `PageController` strips it before it
         * looks the route up.
         *
         * THE HTTP METHOD COMES FROM THE ATTRIBUTE, and `ANY` is the core's `match()`. Two routes
         * of the same name within one provider do not add up — the second replaces the first — so
         * a page that needs one address for GET and POST declares `ANY` and branches inside the
         * method, exactly as `loginAction()` and `formAction()` do.
         */
        foreach ($this->app[PageRegistry::CONTAINER_KEY]->all() as $page) {
            $provider = $this->app['routeManager']
                ->mount($this->prefix.$page->route, PageController::class);

            $provider->match('', true, 'dispatchAction');

            foreach ($page->actions as $route => $action) {
                $name = ltrim(substr($route, strlen($page->route)), '/');

                switch ($action['method']) {
                    case 'GET':
                        $provider->get($name, true, 'dispatchAction');
                        break;
                    case 'POST':
                        $provider->post($name, true, 'dispatchAction');
                        break;
                    default:
                        $provider->match($name, true, 'dispatchAction');
                }
            }
        }

        /*
         * THE RECORD ACTIONS SHARE ONE MOUNT — stage 3b, `<prefix>/rowaction/{entity}/{action}`.
         *
         * THE SHAPE IS THE ONE `/bulk` AND `/form` USE, two placeholders included: the core
         * matches them and hands them to the action method as arguments. That placeholders are
         * refused for project *pages* is not a contradiction — the page dispatcher resolves an
         * address by looking it up and a pattern cannot be looked up, while this is a mount of
         * the package with the core's own matcher behind it (ADR 0029 §3).
         *
         * IT IS MOUNTED ONLY WHEN SOMETHING IS REGISTERED, so a project that declares no action
         * gets no new route at all. The segment stays reserved in `PageRegistry` regardless,
         * because a page that claimed it while the mount was absent would break on the day the
         * first action arrives.
         */
        if (!$this->app[RowActionRegistry::CONTAINER_KEY]->isEmpty()) {
            /*
             * THE SEGMENT IS SPELT OUT HERE AND NOT TAKEN FROM `RowActionRegistry::SEGMENT`,
             * although the constant exists and everything else uses it. `harness-projekt-seite-
             * pruefen.php` finds the admin's mounts by reading this file and matching the literal
             * `->mount($this->prefix.'/<segment>'`, and it does that to hold one invariant: every
             * mount of the package has a reserved segment, because a second mount on one path
             * replaces the first in silence. Written through the constant, this mount would be
             * invisible to exactly the check that exists to catch it. The constant and this
             * literal are asserted to agree in the same gate.
             */
            $this->app['routeManager']
                ->mount($this->prefix.'/rowaction', RowActionController::class)
                ->match('{entity}/{action}', true, 'rowActionAction');
        }
    }

    /**
     * Makes the admin's console commands available.
     *
     * NO OPT-IN LINE IN THE PROJECT. A command a project has to register first is a command
     * nobody finds, and zero configuration is a hard rule here — so it is always *available*
     * while staying entirely optional to *run*.
     *
     * `addCommand()` goes through `$app->extend('dispatcher', …)`, and Pimple freezes a
     * definition the moment it has been read once. This is safe at exactly this point in the
     * boot: `custom/app.php` runs before `bindRoutes()`, and nothing reads `dispatcher` until a
     * controller provider's `connect()` does. Whoever moves this call later gets a
     * `FrozenServiceException`, which is the failure `000-000-0006` of the core already paid
     * for once.
     */
    private function registerCommands(): void
    {
        $this->app['consoleManager']->addCommand(new PublishAssetsCommand());
    }

    /**
     * Hooks the field shaping of stage 2 into the core's schema generation.
     *
     * NO OPT-IN LINE IN THE PROJECT, for the same reason the commands have none: zero
     * configuration is a hard rule, and an `#[Admin]` attribute that only takes effect after a
     * project registers something is an attribute that silently does nothing.
     *
     * `extend('dispatcher', …)` AND NOT `Application::on()`: `on()` is not part of
     * `ApplicationInterface`, which is what this class types `$app` as. `extend()` is both the
     * type-safe route and the one the core itself takes — `Manager\ConsoleManager::addCommand()`
     * registers its listener exactly this way.
     *
     * THE TIMING IS LOAD-BEARING. Pimple freezes a definition the moment it has been read once,
     * and `dispatcher` is a lazy factory. This is safe at exactly this point in the boot because
     * `custom/app.php` runs before `bindRoutes()` and nothing reads `dispatcher` until a
     * controller provider's `connect()` does. Whoever moves this call later gets a
     * `FrozenServiceException` — the same failure `registerCommands()` already documents.
     *
     * Registering reads nothing: no schema, no database, no request. The constructor also runs
     * in every console run and during installation.
     */
    private function registerSchemaListener(): void
    {
        $this->app->extend('dispatcher', static function ($dispatcher) {
            $dispatcher->addListener(ShapingListener::EVENT, new ShapingListener());

            return $dispatcher;
        });
    }

    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * The URL one asset of this package is served under.
     *
     * THE ONE PLACE THAT KNOWS THE SHAPE OF AN ASSET URL. The prefix is the project's choice and
     * the version belongs to the package, so neither may be written out anywhere else: a second
     * place that builds this string is a place that will still say `/admin` after a project
     * picked something else.
     *
     * THE VERSION SEGMENT IS WHAT MAKES THE ADDRESS CACHEABLE FOREVER (ADR 0007). It comes from
     * `Version::VERSION` and is therefore no second thing to maintain — the release moves it.
     *
     * WITH `assetPath` SET IT POINTS AT THE STATIC COPY INSTEAD, and then no PHP is involved in
     * delivering the file at all — the project's `.htaccess` hands out an existing file before
     * it ever reaches the front controller. That is the whole mechanism behind the optional
     * production path; `Command\PublishAssetsCommand` puts the files there.
     *
     * @param string $path path relative to the package's asset directory, e.g. `admin.css`
     */
    public function assetUrl(string $path): string
    {
        $base = $this->assetPath !== ''
            ? $this->assetPath
            : $this->prefix.'/_asset';

        return $base.'/'.Version::VERSION.'/'.ltrim($path, '/');
    }

    /**
     * The address of one file in the project's widget directory.
     *
     * ALWAYS THE ROUTE, NEVER THE STATIC COPY, and that is the one way this differs from
     * `assetUrl()`. `Command\PublishAssetsCommand` copies the package's `public/` and nothing
     * else, so a project file does not exist under `assetPath` — pointing there would be a 404
     * in exactly the setup that is supposed to be the fast one, and it would look like a broken
     * widget rather than a missing copy. The price is that project widget assets are handed out
     * by PHP even in production; the version segment still makes them cacheable forever.
     *
     * @param string $path path relative to the project's widget directory, e.g.
     *                     `controllers/custom-farbwaehler_controller.js`
     */
    public function projectAssetUrl(string $path): string
    {
        return $this->prefix.'/_asset/'.Version::VERSION.'/'.AssetController::PROJECT_DIR.'/'.ltrim($path, '/');
    }

    /**
     * The directory holding the project's own widget fragments, or an empty string for none.
     */
    public function widgetRoot(): string
    {
        return $this->widgetRoot;
    }

    /**
     * The URL path of the static asset copy, or an empty string when the route serves them.
     */
    public function getAssetPath(): string
    {
        return $this->assetPath;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * The web fonts to declare — the project's where it passed the option, the package's own two
     * otherwise, and none at all where it passed an empty list.
     *
     * IT REPLACES, IT DOES NOT MERGE, and that is the one way this differs from `getBrand()`.
     * A font list has no keys to fall back per entry, and merging would mean a project that
     * names its own body typeface silently also declares `@font-face` for Inter — bytes it
     * never asked for, and a family its tokens no longer name. So: mention the option and you
     * own the whole list.
     *
     *
     * @return list<array{family: string, url: string, weight: string, style: string}>
     */
    public function getFonts(): array
    {
        if ($this->fontsPassed) {
            return $this->fonts;
        }

        $fonts = array();

        foreach (self::FONT_FILES as $font) {
            $font['url'] = $this->assetUrl($font['url']);
            $fonts[]     = $font;
        }

        return $fonts;
    }

    /**
     * The logo, its version for dark surfaces and the favicon — the project's where it set one,
     * the package's own otherwise, and an empty string where the project switched it off.
     *
     * THE FALLBACK IS PER KEY, NOT PER OPTION (000-007-0002), and that is the whole reason
     * `validateBrand()` returns only the keys a project actually passed. A project that sets
     * `favicon` alone keeps the package's two logos; with a per-option fallback it would have
     * lost both by naming one.
     *
     * AN EMPTY STRING IS THE OFF SWITCH and must not come back as the default:
     * `'logo' => ''` means „no logo here", which is a different statement from not mentioning
     * `logo` at all. Both used to collapse into the same empty string, and with a default behind
     * them there would have been no way to say the first one.
     *
     * @return array{logo: string, logoInverse: string, favicon: string}
     */
    public function getBrand(): array
    {
        $brand = array();

        foreach (self::BRAND_KEYS as $key) {
            $brand[$key] = array_key_exists($key, $this->brand)
                ? $this->brand[$key]
                : $this->assetUrl(self::BRAND_FILES[$key]);
        }

        return $brand;
    }

    /**
     * The project's own values for the admin's design tokens, empty where it set none.
     *
     * @return array<string,string>
     */
    public function getTokens(): array
    {
        return $this->tokens;
    }

    /**
     * The entities the admin administers, in the order the schema lists them.
     *
     * RESOLVED HERE AND NOT IN THE CONSTRUCTOR, and that is load-bearing. The manager is built
     * while `custom/app.php` runs, which is before `bindRoutes()` and long before a request is
     * dispatched. Reading the schema at that moment would open the database on every request,
     * console run and install — including the ones that have no database yet.
     *
     * THE SCHEMA COMES FROM THE `SchemaClient` AND NOWHERE ELSE. It is the admin's single reader;
     * going around it would build the schema a second time in the same request, and two readers
     * are how a menu and a form end up disagreeing. The client also owns the detail that `_hash`
     * sits in among the entity names.
     *
     * @return list<string>
     */
    public function getEntities(): array
    {
        if ($this->entities !== []) {
            return $this->entities;
        }

        return $this->app[SchemaClient::CONTAINER_KEY]->getEntityNames();
    }

    /**
     * Checks the URL path of the static asset copy.
     *
     * THE ONE RULE THAT MATTERS: IT MUST NOT LIE UNDER THE ADMIN PREFIX. The front controller
     * only runs for a path that is not an existing directory, so a copy inside
     * `<docroot><prefix>/` would make `<prefix>/` itself a real directory — and the admin's own
     * entry page would stop reaching PHP and answer 403 or a directory listing instead. The
     * optimisation would switch off exactly the page it is meant to speed up. That is the heart
     * of ADR 0007 and the reason this check exists rather than a comment.
     *
     * @param mixed $assetPath
     *
     * @throws \InvalidArgumentException on a path that cannot work
     */
    /**
     * The thumbnail alias the file manager previews with.
     *
     * `pim_list` BY DEFAULT, AND THAT IS A MEASURED CHOICE. `appcms:install` creates exactly two
     * rows — `pim_list` at 200x200 with `doCut`, and `pim_small` at 320 wide with no height. The
     * cut one is the right default for a table: every preview comes back at the same size, so the
     * rows cannot shift because one image is portrait. `pim_small` would hand back a different
     * height per image.
     *
     * A PROJECT MAY NAME ANOTHER ONE, because the rows are data and a project can add its own.
     * The schema does not say which aliases exist (Schema-Vertrag L25), so this cannot be derived
     * and has to be configurable.
     */
    public function getThumbnailAlias(): string
    {
        return $this->thumbnailAlias;
    }

    /**
     * ONE RULE FOR BOTH OPTIONS, AND IT CARRIES THE OPTION'S NAME. `thumbnailAliases` validates
     * every entry through here, so a message hard-coded to `thumbnailAlias` would send a project
     * looking at the wrong line of its configuration.
     *
     * @param mixed $alias
     */
    private static function validateThumbnailAlias($alias, string $option = 'thumbnailAlias'): string
    {
        if (!is_string($alias) || $alias === '') {
            throw new \InvalidArgumentException(sprintf(
                'The option "%s" must name a non-empty alias, for example "pim_list".',
                $option
            ));
        }

        /*
         * IT BECOMES A PATH SEGMENT, so it may not carry a slash or a dot-dot. The core looks the
         * value up as a database alias and would not find such a row — but the string would
         * already have travelled through the URL by then, and an address built from
         * unvalidated configuration is the shape of ADR 0007's asset-path rule for the same
         * reason.
         */
        if (preg_match('#^[A-Za-z0-9_-]+$#', $alias) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'The alias "%s" in option "%s" must consist of letters, digits, underscores and hyphens only.',
                $alias,
                $option
            ));
        }

        return $alias;
    }

    /**
     * The derivatives a file's own page lists.
     *
     * A SECOND OPTION AND NOT A WIDENED `thumbnailAlias` (ADR 0022). The two answer different
     * questions — which single derivative the listing shows as a thumbnail, and which ones the
     * detail page enumerates. Folded into one list, the listing's thumbnail would hang on the
     * order of a list maintained for the detail page: reordering there would change the
     * overview without anybody asking for it.
     *
     * EMPTY BY DEFAULT, AND THE DETAIL PAGE THEN LISTS NOTHING. Which `PIM\ThumbnailSetting`
     * rows an installation has cannot be found out from here (Schema-Vertrag L25), so a
     * non-empty default would be a guess — and a guessed alias produces a broken entry on a
     * page whose whole job is to tell the editor what exists.
     *
     * @return list<string>
     */
    public function getThumbnailAliases(): array
    {
        return $this->thumbnailAliases;
    }

    /**
     * @param mixed $aliases
     *
     * @return list<string>
     */
    /**
     * The `widgetRoot` option: the directory a project keeps its own widget fragments in.
     *
     * ONLY THE SHAPE IS CHECKED, NOT WHETHER THE DIRECTORY EXISTS. The option is read while
     * `custom/app.php` runs — in every console run and in `appcms:install` too — and this class
     * touches no filesystem there. A directory that is missing surfaces on the first render, from
     * Twig, naming the template it looked for; that is a better message than one invented here,
     * and it arrives at the moment someone is actually looking at a form.
     *
     * An absolute path is required because a relative one would be read against the working
     * directory, which differs between the web entry point and a console run — the one kind of
     * bug that only shows up in half the ways a project is used.
     *
     * @param mixed $value
     *
     * @throws \InvalidArgumentException when the option is neither empty nor an absolute path
     */
    private static function validateWidgetRoot($value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('The option "widgetRoot" must be an absolute path to the directory holding your widget fragments, for example __DIR__ . "/widgets". Leave it out if you ship none.');
        }

        $root = rtrim(trim($value), '/');

        if ($root === '') {
            return '';
        }

        if (strpos($root, '/') !== 0) {
            throw new \InvalidArgumentException(sprintf('The option "widgetRoot" needs an absolute path; "%s" is relative and would be read against the working directory, which is not the same for a request and for a console run. Use __DIR__ . "/widgets".', $root));
        }

        return $root;
    }

    /**
     * The `pages` option: the callback a project registers its admin pages in, or nothing.
     *
     * ONLY THE SHAPE IS CHECKED HERE. What the callback does is checked by `PageRegistry` when it
     * runs — which is still inside this constructor, so a bad page is just as loud, only with a
     * message about the page instead of about the option.
     */
    private static function validatePages($value): ?\Closure
    {
        if ($value === null) {
            return null;
        }

        if (!is_callable($value)) {
            throw new \InvalidArgumentException('The option "pages" must be a callable that takes the PageRegistry, for example static function (PageRegistry $registry) { $registry->register(\Custom\Admin\NewsletterPage::class); }. Leave it out to register no pages of your own.');
        }

        return \Closure::fromCallable($value);
    }

    /**
     * The `rowActions` option: the callback a project registers its record actions in, or nothing.
     *
     * ONLY THE SHAPE IS CHECKED HERE, as with `pages`. What the callback does is checked by
     * `RowActionRegistry` while it runs — still inside this constructor, so a bad action is just
     * as loud, only with a message about the action instead of about the option.
     */
    private static function validateRowActions($value): ?\Closure
    {
        if ($value === null) {
            return null;
        }

        if (!is_callable($value)) {
            throw new \InvalidArgumentException('The option "rowActions" must be a callable that takes the RowActionRegistry, for example static function (RowActionRegistry $registry) { $registry->register(\Custom\Admin\WordExportAction::class); }. Leave it out to register no record actions of your own.');
        }

        return \Closure::fromCallable($value);
    }

    /**
     * The `widgets` option: what a project registers its own field widgets in.
     *
     * A callback rather than a list, because a list would have to spell the two override kinds of
     * ADR 0013 as data and would then need its own grammar, its own validation and its own error
     * messages — while `WidgetRegistry` already is that grammar. The callback also puts the
     * registration inside the one window where it is guaranteed to be in time (ADR 0027).
     *
     * @param mixed $value
     *
     * @throws \InvalidArgumentException when the option is neither absent nor callable
     */
    private static function validateWidgets($value): ?\Closure
    {
        if ($value === null) {
            return null;
        }

        if (!is_callable($value)) {
            throw new \InvalidArgumentException('The option "widgets" must be a callable that takes the WidgetRegistry, for example static function (WidgetRegistry $registry) { $registry->registerType(\'string\', \'custom-farbwaehler\'); }. Leave it out to register no widgets of your own.');
        }

        return \Closure::fromCallable($value);
    }

    /**
     * The `ui` option: stage 3 of the shaping cascade, the project's own UI configuration.
     *
     * THE VALUE IS THE ARRAY, NOT A PATH TO IT. A project writes
     * `'ui' => require __DIR__ . '/admin.php'`, so the `require` stays on the project's side.
     * That spares this package a project-root notion it has nowhere else, and it keeps the
     * package-wide promise ADR 0028 narrowed down: setting an option touches no file system.
     *
     * ONLY THE FORM IS CHECKED HERE, NEVER THE EXISTENCE. Whether an entity key or a field name
     * occurs in the schema at all is checked by the merge in `SchemaClient::getSchema()`. It
     * cannot be checked here: the constructor must not load the schema (ADR 0028), which is also
     * why `getEntities()` reads it only on access. Both halves fail loudly and both name the
     * entity and the key, because a typo in a third configuration layer is silent otherwise and
     * "my configuration does nothing" is the most expensive failure this layer can produce
     * (ADR 0031).
     *
     * @param mixed $ui
     *
     * @return array<string,array<string,mixed>>
     *
     * @throws \InvalidArgumentException on anything but the four settings of UI_KEYS, in shape
     */
    private static function validateUi($ui): array
    {
        if (!is_array($ui)) {
            throw new \InvalidArgumentException('The option "ui" must be an array of entity name => settings, for example ["Angebot" => ["label" => "Maschinen"]]. It is usually written as \'ui\' => require __DIR__ . \'/admin.php\'. Leave it out to configure nothing.');
        }

        $checked = array();

        foreach ($ui as $entity => $settings) {
            if (!is_string($entity) || $entity === '') {
                throw new \InvalidArgumentException('The option "ui" must be keyed by non-empty entity names, for example "Angebot" or "PIM\File".');
            }

            if (!is_array($settings)) {
                throw new \InvalidArgumentException(sprintf('Entity "%s" in the option "ui" must hold an array of settings, for example ["label" => "Maschinen"].', $entity));
            }

            $unknown = array_diff(array_keys($settings), self::UI_KEYS);
            if ($unknown !== []) {
                throw new \InvalidArgumentException(sprintf(
                    'Unknown setting(s) for entity "%s" in the option "ui": %s. Known are: %s.',
                    $entity,
                    implode(', ', array_map('strval', $unknown)),
                    implode(', ', self::UI_KEYS)
                ));
            }

            $entry = array();

            if (array_key_exists('label', $settings)) {
                if (!is_string($settings['label']) || $settings['label'] === '') {
                    throw new \InvalidArgumentException(sprintf('The setting "label" of entity "%s" in the option "ui" must be a non-empty string.', $entity));
                }

                $entry['label'] = $settings['label'];
            }

            if (array_key_exists('list', $settings)) {
                $entry['list'] = self::validateUiFieldNames($settings['list'], $entity, 'list');
            }

            /*
             * `hints` IST DER WEG FUER FELDER, DIE EIN PROJEKT NICHT ANNOTIEREN KANN
             * (000-002-0015). `#[Admin(description: …)]` haengt am Datenmodell; die Felder des
             * Cores und die seiner eigenen Datenbereiche gehoeren dem Projekt nicht. Ohne
             * diesen Schluessel waere die Beschreibung genau dort nicht zu setzen, wo sie am
             * haeufigsten gebraucht wird.
             */
            if (array_key_exists('hints', $settings)) {
                if (!is_array($settings['hints']) || $settings['hints'] === []) {
                    throw new \InvalidArgumentException(sprintf('The setting "hints" of entity "%s" in the option "ui" must be a non-empty array, keyed by field name.', $entity));
                }

                foreach ($settings['hints'] as $field => $text) {
                    if (!is_string($field) || $field === '' || !is_string($text) || trim($text) === '') {
                        throw new \InvalidArgumentException(sprintf('The setting "hints" of entity "%s" in the option "ui" must map non-empty field names to non-empty strings.', $entity));
                    }
                }

                $entry['hints'] = $settings['hints'];
            }

            if (array_key_exists('tabs', $settings)) {
                if (!is_array($settings['tabs'])) {
                    throw new \InvalidArgumentException(sprintf('The setting "tabs" of entity "%s" in the option "ui" must be an array of tab name => field names.', $entity));
                }

                $tabs = array();

                foreach ($settings['tabs'] as $tab => $fields) {
                    if (!is_string($tab) || $tab === '') {
                        throw new \InvalidArgumentException(sprintf('The setting "tabs" of entity "%s" in the option "ui" must be keyed by non-empty tab names.', $entity));
                    }

                    $tabs[$tab] = self::validateUiFieldNames($fields, $entity, sprintf('tabs.%s', $tab));
                }

                /*
                 * THE KEY ORDER IS DATA HERE, not an accident of writing. It is the tab order of
                 * the form (005-005-0005), so the array is taken as it was written and never
                 * sorted on the way through.
                 */
                $entry['tabs'] = $tabs;
            }

            if (array_key_exists('widgets', $settings)) {
                if (!is_array($settings['widgets'])) {
                    throw new \InvalidArgumentException(sprintf('The setting "widgets" of entity "%s" in the option "ui" must be an array of field name => widget key.', $entity));
                }

                $widgets = array();

                foreach ($settings['widgets'] as $field => $key) {
                    if (!is_string($field) || $field === '') {
                        throw new \InvalidArgumentException(sprintf('The setting "widgets" of entity "%s" in the option "ui" must be keyed by non-empty field names.', $entity));
                    }

                    if (!is_string($key) || $key === '') {
                        throw new \InvalidArgumentException(sprintf('The widget key for field "%s" of entity "%s" in the option "ui" must be a non-empty string, for example "textarea" or "custom-farbwaehler".', $field, $entity));
                    }

                    /*
                     * WHETHER THE KEY EXISTS IS NOT DECIDED HERE. A project key is registered
                     * through the `widgets` option, whose callback runs later, in the registry's
                     * factory (ADR 0027) — so at this moment the set of valid keys is not yet
                     * complete. An unknown key resolves the way an unknown key always has.
                     */
                    $widgets[$field] = $key;
                }

                $entry['widgets'] = $widgets;
            }

            $checked[$entity] = $entry;
        }

        return $checked;
    }

    /**
     * One list of field names inside the `ui` option.
     *
     * @param mixed $fields
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException when the value is not a list of non-empty field names
     */
    private static function validateUiFieldNames($fields, string $entity, string $setting): array
    {
        if (!is_array($fields)) {
            throw new \InvalidArgumentException(sprintf('The setting "%s" of entity "%s" in the option "ui" must be a list of field names, for example ["angebotsnr", "thema"].', $setting, $entity));
        }

        foreach ($fields as $field) {
            if (!is_string($field) || $field === '') {
                throw new \InvalidArgumentException(sprintf('The setting "%s" of entity "%s" in the option "ui" must contain non-empty field names only.', $setting, $entity));
            }
        }

        /*
         * THE ORDER IS KEPT AND THE KEYS ARE DROPPED. The order is the stated column or field
         * order (005-005-0003); the keys never carried meaning, and a gap in them would travel
         * into the merge as a hole.
         */
        return array_values($fields);
    }

    private static function validateThumbnailAliases($aliases): array
    {
        if (!is_array($aliases)) {
            throw new \InvalidArgumentException('The option "thumbnailAliases" must be a list of aliases, for example ["pim_list", "pim_small"]. An empty list means the detail page lists no derivatives.');
        }

        $checked = array();

        foreach ($aliases as $alias) {
            /*
             * THE SAME RULE AS THE SINGLE ALIAS, and it is validated for the same reason: the
             * value becomes a path segment of an address this package builds, so a slash or a
             * dot-dot would travel through the URL before the core ever failed to find the row
             * (ADR 0007).
             */
            $checked[] = self::validateThumbnailAlias($alias, 'thumbnailAliases');
        }

        /*
         * DUPLICATES ARE DROPPED RATHER THAN LISTED TWICE. The same alias twice is a typo in the
         * project's configuration, and two identical entries on the page would each request the
         * same derivative — the editor would read it as two sizes that happen to match.
         */
        return array_values(array_unique($checked));
    }

    /**
     * The file types the upload offers the browser as a pre-check.
     *
     * EMPTY BY DEFAULT, AND THAT IS THE HONEST VALUE. What a project actually accepts is decided
     * by the core's `FILE_ALLOWED_TYPES` and the extension blocklist in
     * `Classes/File/UploadValidator.php` — and neither is readable through any API endpoint, the
     * same situation as the thumbnail aliases (Schema-Vertrag L25). A list guessed here would be
     * wrong in the unpleasant direction: it would turn away a file the server would have taken.
     * So the browser pre-checks only what a project states, and states nothing by default.
     *
     * THE SERVER STAYS THE AUTHORITY even when this is set. The value is comfort — it spares the
     * editor a pointless upload, it never decides the outcome (ADR 0021).
     */
    public function getUploadAccept(): string
    {
        return $this->uploadAccept;
    }

    /** Where `CoreLog` appends, or `''` when the project did not ask for a log. */
    public function getLog(): string
    {
        return $this->log;
    }

    /**
     * OFF UNLESS ASKED FOR, and a path rather than a flag.
     *
     * A boolean would have to invent a location, and every invented location is wrong for
     * somebody — a package that installs with no configuration has no business deciding where a
     * project writes files. Naming the path makes the project say it, and an empty value is the
     * honest default: no file, no writes, no directory created behind anyone's back.
     *
     * THE DIRECTORY MUST EXIST. It is not created here: a package that creates directories
     * outside its own tree is a package that surprises its host, and a typo would silently grow
     * one rather than being reported.
     *
     * @param mixed $log
     */
    private static function validateLog($log): string
    {
        if (!is_string($log)) {
            throw new \InvalidArgumentException('The option "log" must be a string path, for example "data/logs/admin.log". Empty means no logging.');
        }

        $log = trim($log);

        if ($log === '') {
            return '';
        }

        $directory = \dirname($log);

        if (!is_dir($directory)) {
            throw new \InvalidArgumentException(sprintf(
                'The option "log" points at "%s", but the directory "%s" does not exist. Create it, or leave the option empty to switch logging off.',
                $log,
                $directory
            ));
        }

        return $log;
    }

    /**
     * @param mixed $accept
     */
    private static function validateUploadAccept($accept): string
    {
        if (!is_string($accept)) {
            throw new \InvalidArgumentException('The option "uploadAccept" must be a string, for example "image/*,.pdf". Empty means no pre-check in the browser.');
        }

        $accept = trim($accept);

        if ($accept === '') {
            return '';
        }

        /*
         * IT ENDS UP IN AN HTML ATTRIBUTE AND IN A JAVASCRIPT COMPARISON, so the character set is
         * held to what an `accept` value legitimately needs: media types, extensions, the `*`
         * wildcard and the commas between them. Twig escapes the attribute anyway — this is the
         * same stance `validateAssetPath()` and `validateThumbnailAlias()` take, namely that
         * configuration is validated where a project looks at it, not where it later travels.
         */
        if (preg_match('#^[A-Za-z0-9/.*+,\- ]+$#', $accept) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'The option "uploadAccept" carries "%s", which is not a list of media types or extensions — expected something like "image/*,.pdf".',
                $accept
            ));
        }

        return $accept;
    }

    private static function validateAssetPath($assetPath, string $prefix): string
    {
        if ($assetPath === '' || $assetPath === null) {
            return '';
        }

        if (!is_string($assetPath)) {
            throw new \InvalidArgumentException('The option "assetPath" must be a string, for example "/admin-assets".');
        }

        if (!str_starts_with($assetPath, '/')) {
            throw new \InvalidArgumentException(sprintf('The asset path "%s" must start with a slash, for example "/admin-assets".', $assetPath));
        }

        if (str_ends_with($assetPath, '/')) {
            throw new \InvalidArgumentException(sprintf('The asset path "%s" must not end with a slash — the version segment is appended.', $assetPath));
        }

        if ($assetPath === $prefix || str_starts_with($assetPath, $prefix.'/')) {
            throw new \InvalidArgumentException(sprintf(
                'The asset path "%s" must not lie under the admin prefix "%s". A directory there '
                .'stops the prefix itself from reaching the front controller, and the admin\'s '
                .'entry page would no longer answer. Pick a path next to it, for example "%s-assets".',
                $assetPath,
                $prefix,
                rtrim($prefix, '/')
            ));
        }

        $firstSegment = strtolower(explode('/', ltrim($assetPath, '/'))[0]);

        if ($firstSegment === '' || str_starts_with($firstSegment, '.')) {
            throw new \InvalidArgumentException(sprintf('The asset path "%s" must name a directory and must not start with a dot.', $assetPath));
        }

        if (in_array($firstSegment, self::BLOCKED_ASSET_SEGMENTS, true)) {
            throw new \InvalidArgumentException(sprintf(
                'The asset path "%s" starts with "%s", which the project\'s .htaccess answers '
                .'with 403 — nothing copied there can be fetched. Reserved are: %s.',
                $assetPath,
                $firstSegment,
                implode(', ', self::BLOCKED_ASSET_SEGMENTS)
            ));
        }

        return $assetPath;
    }

    /**
     * @param mixed $prefix
     *
     * @throws \InvalidArgumentException
     */
    private static function validatePrefix($prefix): string
    {
        if (!is_string($prefix) || $prefix === '') {
            throw new \InvalidArgumentException('The option "prefix" must be a non-empty string, for example "/admin".');
        }

        if (!str_starts_with($prefix, '/')) {
            throw new \InvalidArgumentException(sprintf('The prefix "%s" must start with a slash, for example "/admin".', $prefix));
        }

        if (str_ends_with($prefix, '/')) {
            throw new \InvalidArgumentException(sprintf('The prefix "%s" must not end with a slash — the routes add it.', $prefix));
        }

        /*
         * A dot would survive into the controller key. The core builds
         * `<mountPath>.controller:<action>`, lowercases it, turns the colon into a dot and
         * splits the result to assemble its event names — `pim.controller.before.<part0>.<part2>`
         * in `BaseControllerProvider`. An extra dot shifts those parts, so the before and after
         * events fire under names nobody subscribed to. Nothing crashes; the hooks simply stop
         * arriving, which is the kind of defect one looks for everywhere except in the prefix.
         */
        if (str_contains($prefix, '.')) {
            throw new \InvalidArgumentException(sprintf('The prefix "%s" must not contain a dot — the core builds its controller key from it.', $prefix));
        }

        $firstSegment = strtolower(explode('/', ltrim($prefix, '/'))[0]);
        if (in_array($firstSegment, self::RESERVED_PREFIXES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'The prefix "%s" collides with the core route "/%s". Reserved are: /%s.',
                $prefix,
                $firstSegment,
                implode(', /', self::RESERVED_PREFIXES)
            ));
        }

        return $prefix;
    }

    /**
     * @param mixed $title
     *
     * @throws \InvalidArgumentException
     */
    private static function validateTitle($title): string
    {
        if (!is_string($title) || trim($title) === '') {
            throw new \InvalidArgumentException('The option "title" must be a non-empty string.');
        }

        return $title;
    }

    /**
     * The project's own logo and favicon — the `brand` option (story 016-002).
     *
     * UNSET MEANS THE PACKAGE'S OWN FILE since 000-007-0002, and an EMPTY STRING means none at
     * all — the templates render neither element for an empty one: no placeholder, no empty
     * frame, no gap in the layout. Until 1.3.0 both cases were the same empty string and a
     * project that passed nothing saw no mark; now it sees the package's. The switch-off is
     * `'logo' => ''`.
     *
     * `logoInverse` WITHOUT `logo` IS NOT AN ERROR. The two are read in different places — the
     * sidebar and the sign-in mask — so a project may well have a mark for only one of them.
     * Each place decides on its own value, and neither stands in for the other.
     *
     * IT RETURNS ONLY THE KEYS THE PROJECT PASSED (000-007-0002) — not three keys with empty
     * strings for the rest. That distinction is what lets `getBrand()` tell „not mentioned"
     * (take the package's own file) from „set to empty" (show none), and it is the only reason
     * this method does not normalise.
     *
     * @param mixed $brand
     *
     * @return array<string,string> the passed keys only, an empty value meaning „none here"
     */
    private static function validateBrand($brand): array
    {
        if (!is_array($brand)) {
            throw new \InvalidArgumentException('The option "brand" must be an array, for example ["logo" => "/img/logo.svg"].');
        }

        $unknown = array_diff(array_keys($brand), self::BRAND_KEYS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown key(s) in the option "brand": %s. Known are: %s.',
                implode(', ', array_map('strval', $unknown)),
                implode(', ', self::BRAND_KEYS)
            ));
        }

        $result = array();

        foreach (self::BRAND_KEYS as $key) {
            if (!array_key_exists($key, $brand)) {
                continue;
            }

            $value = $brand[$key];

            if (!is_string($value)) {
                throw new \InvalidArgumentException(sprintf('The key "%s" of the option "brand" must be a string URL.', $key));
            }

            $value = trim($value);

            $result[$key] = $value === '' ? '' : self::validateBrandUrl($key, $value);
        }

        return $result;
    }

    /**
     * One brand URL, checked where the project looks at it.
     *
     * THE RULE ITSELF LIVES IN `Asset\AssetUrl` SINCE 017-001-0003, because the option `fonts`
     * needs exactly the same one and had a second copy of it for a while — a copy that a change
     * here would silently have left behind. What stays here is the wording: a project reading
     * the refusal has to be pointed at the key it typed.
     */
    private static function validateBrandUrl(string $key, string $value): string
    {
        return AssetUrl::check(sprintf('The key "%s" of the option "brand"', $key), $value);
    }

    /**
     * @param mixed $entities
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     */
    private static function validateEntities($entities): array
    {
        if (!is_array($entities)) {
            throw new \InvalidArgumentException('The option "entities" must be an array of entity names.');
        }

        foreach ($entities as $entity) {
            if (!is_string($entity) || $entity === '') {
                throw new \InvalidArgumentException('The option "entities" must contain non-empty entity names only.');
            }
        }

        return array_values($entities);
    }
}
