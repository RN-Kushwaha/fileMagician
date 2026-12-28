# Architecture

fileMagician is a modular monolith. A single PHP process handles a request, and the manager ships as one deployment. Exported sites have their own standalone form receiver. Neither deployment needs Composer, Node.js or the source tree.

## Where code lives

- [Core](src/Core/) owns HTTP and CLI startup, route resolution, authentication and CSRF checks, project selection, path validation and private storage. Shared storage depends on a [workspace recovery contract](src/Core/Storage/RecoveryWorkspace.php) implemented by Files.
- [Modules](src/Modules/) groups code by feature. Use only the folders a feature needs. A feature used by other modules can expose a service or browser helper without registering an HTTP route.
- [Shared](src/Shared/) contains reusable PHP components, views, browser helpers and base styles.

Within a feature, keep request parsing and response handling in `Controllers/`, operations in `Services/`, persistence in `Repositories/`, transport integrations in `Providers/` and data objects in `DTOs/`. Share an operation through a service or repository when several controllers need it. Keep templates in `Views/`, JavaScript and TypeScript in `Scripts/`, and SCSS in `Styles/`.

For example, [PageBuilder](src/Modules/PageBuilder/) owns the editor and draft lifecycle. [Notes](src/Modules/Notes/) owns notebook content. Both use [ProjectDocument](src/Core/Storage/ProjectDocument.php) for private paths, locking and revision checks. [Forms](src/Modules/Forms/) owns the exported receiver and submission storage. [Mail](src/Modules/Mail/) supplies message delivery and inbox tools. [MediaLibrary](src/Modules/MediaLibrary/) discovers installation, shared and project media at runtime. See the [media folder guide](DEPLOY.md#page-builder-media-folders) for locations and validation.

## Configuration and internal headers

[Config](src/Core/Configuration/Config.php) checks the PHP environment before reading the [private INI keys](DEPLOY.md#configuration-names). The [development launcher](tools/dev.mjs) supplies `FM_DEV_HOME` and optionally `FM_DEV_WORKSPACE` to PHP. It generates `FM_DEV_TERMINAL_PORT` and `FM_DEV_TERMINAL_SECRET` for its loopback terminal bridge. The shell starts with `FM_` variables removed.

The browser and manager use `X-FM-View` to identify drawer responses and `X-FM-Review` to check routing support. The local terminal bridge uses `X-FM-Bridge` and `X-FM-Renew`. Keep each header in sync with its corresponding PHP server key, such as `HTTP_X_FM_VIEW`.

## Adding an endpoint

1. Create a PSR-4 class under `src/Modules/<Feature>/Controllers/` with a public static `dispatch()` method. Each class, interface, trait or enum has its own file. Use a semicolon-style namespace declaration.
2. Register the name, clean path, methods and controller class in the module’s `routes.php`. See [Files routes](src/Modules/Files/routes.php). Reference the controller with `::class` so the compiler can resolve it without instantiating it. Route names and paths must be unique.
3. The [dispatcher](src/Core/Routing/dispatch.php) checks authentication, method, CSRF and project access. By default, a managed installation requires a project and POST is blocked on read-only projects. Use the explicit route options only where the feature requires a different scope. Keep operation-level authorization in the handler. Login and session renewal have dedicated checks.
4. Generate URLs through `routeUrl()` in PHP or JavaScript. Both use the same path definitions. Browser configuration excludes controller names and access rules.
5. Include templates through a literal path such as `require __DIR__ . '/../Views/index.php';`. Use fully qualified class names within templates so they resolve identically when inlined. Shared component functions are discovered under `Shared/Components/` and `Modules/*/Views/Components/`. Keep component declarations free of request-time side effects.

Authenticated JavaScript uses [request()](src/Shared/Scripts/api.js) for JSON responses and [sessionFetch()](src/Shared/Scripts/session.js) for other response types. Pass write data as fields or FormData. The session helper reads the current token from the page session and sets `X-CSRF-Token` on same-origin writes. Keep tokens out of URLs and restrict search parameters to known filters. Native authenticated POST forms supply a hidden `csrf` field. The standalone public receiver has a separate authorization model.

## Runtime performance

The manager requests `compact=1` on folder listings. Files include their workspace ID, size, permissions, timestamps and a thumbnail flag when supported. The browser derives display names and scoped download URLs as needed. The default response still includes full metadata and URLs. Tree reads check only file types. Detailed listings use one non-following stat snapshot per entry. Image inspection and downloads resolve the authorized file separately.

The [folder reader](src/Modules/Files/Scripts/folderReads.js) shares identical requests only while they are in flight and runs at most six at once. Refreshes and path changes invalidate pending lookups. The explorer, folder views and ancestor columns reuse keyed elements. Above 200 entries, [rowWindow](src/Modules/Files/Scripts/rowWindow.ts) renders the visible rows with a ten-row buffer. Selection and sorting operate on the full data. Workspace search, backup and the notes editor load on first use.

Thumbnail requests check access and inspect the source before looking up a preview. The cache uses the resolved path, content digest and output format. Private state holds up to 256 slots of 32 KiB each (8 MiB total, excluding temporary writes). A collision, damaged record or change to the source causes regeneration. The cache is disposable and never stores the original file as a fallback.

Read-only pages release the PHP session lock after authentication. Session expiry and revocation are checked on each request, while repeated reads within the same second skip redundant SQLite updates. Workspace locks still protect filesystem reads, writes and recovery. Schema version 3 adds a partial index for error logs in the manager’s optional private SQLite database.

## Staging and releases

[StageLocation](src/Core/Storage/StageLocation.php) resolves the project first, then binds a staging identifier to a specific directory and filesystem identity. Both URL builders preserve this context for editor operations. The workspace root scopes history, checkpoints, Trash and activity. A distinct workspace version scopes CSRF tokens. The [Releases module](src/Modules/Releases/) operates on the approved live workspace. Creation, removal, publishing and rollback take the exclusive workspace configuration lock before the ordinary file lock so cleanup and activation cannot race requests from other editor sessions. Other release requests hold a shared configuration lock.

[ReleaseTree](src/Modules/Releases/Services/ReleaseTree.php) applies the same path policy to planning, comparison and publication. Live content, the original snapshot and the staged copy are independent inputs. The reviewed revision binds all three. Both publishers persist intent before touching live content. The file journal records the live directory identity and advances a cursor just before each mutation. Recovery examines only the attempted prefix. A static switch rechecks the identities and fingerprints of both trees before replacing the active link. The deployment guide describes external writer limits and [host requirements](DEPLOY.md#staging-and-releases).

### Scoped AI changes

The [Assistant module](src/Modules/Assistant/) accepts signed-in staging requests only. An opaque stage resolves its live project for exclusions and project-scoped provider settings. Proposals belong to one staging directory. The preview digest binds its version, provider settings revision, instructions, request, excerpts and full source hashes. A session holds up to ten single-use review handles for ten minutes. Sending consumes the handle under the session lock, regenerates the context and checks the saved digest. The project rate limit and quota check run before the outbound request. Provider calls use fixed HTTPS endpoints and never acquire the workspace write lock. No model tools are registered.

A provider can return only plain explanations or numbered edits. The server maps each number back to a selected editable range. The apply endpoint accepts a stored proposal ID and selected numbers. It reloads all context under the workspace lock, including read-only files, before any edit. The existing file batch journal handles interrupted replacements. Scoped checkpoints record only approved paths before and after the batch. Stage removal clears the proposal history. A per-stage index holds only history summaries. Writers invalidate it under the project lock before replacing a record so a later read can rebuild it after interruption. Local tasks have a separate explicit action and use only host-defined arguments. The production build cannot enable them.

## Browser assets

[Vite](vite.config.mjs) discovers `Scripts/*.entry.js` in modules and Shared. A PHP-facing entry called `example.entry.js` becomes `js/example.js` in development. Use `example.dev.entry.js` for a development-only page. Vite still builds its local script, excludes it from the release inventory and rejects production chunks that import it. Entry names must be unique. Put internal helpers in ordinary imported files. Group larger features by responsibility within `Scripts/`, as in [Page Builder](src/Modules/PageBuilder/Scripts/).

Vite discovers `src/Modules/*/Styles/index.scss` at build time and inserts those entries into the [shared stylesheet](src/Shared/Styles/style.scss). Each module loads its own partials with Sass `@use` in the desired order. For example, the [image studio entry](src/Modules/Images/Styles/index.scss) loads `_canvas.scss` before `_toolbar.scss`. Modules without styles can omit the directory.

The [Vite configuration](vite.config.mjs) preserves the relative order of existing modules that share selectors. New modules follow alphabetically and need no registration. Shared overrides still load last. All rules compile into one local `assets/css/style.css`. The release adds a content hash to its filename. Restart the watcher when adding or renaming an entry point. Run `make test-styles` to check discovery, partial ordering and reachability.

Use a literal path such as `assetUrl('assets/js/manager.js')` in PHP templates. [The linker](tools/bundle-php.php) replaces each call with the installation base URL and the final filename from [the verified build inventory](tools/bundle-assets.php). Unknown or dynamic references fail the build. To reuse the same URL for a preload and a script tag, assign it to a variable in the view. Only the base URL depends on the request, so the ZIP works at the domain root and in subfolders.

For a separate module such as a worker or preview, import its URL with `import workerUrl from 'virtual:entry-url/office-worker'`. Vite links the URL relative to the calling module and fingerprints both scripts when the worker changes. Ace’s loader receives the final filenames for its classic scripts from `virtual:ace-assets`. These browser-only files use hashed names in development too. The production PHP and route configuration contain no asset manifest. The release identifier remains independent of asset URLs.

[Asset budgets](tools/asset-budgets.mjs) cap the stylesheet, all packaged JavaScript and each main screen’s initial scripts. Initial counts include the shared entry and the static dependency graph once per page. The package total also covers deferred chunks, language bundles and workers. Run `make test-assets` to check the limits and compare Ace definitions against the installed dependency.

## Exported form receiver

[Receiver/index.php](src/Modules/Forms/Receiver/index.php) is the second PHP entry point. It loads the development autoloader and passes the deployed site directory to the [worker](src/Modules/Forms/Receiver/Worker.php) for CLI commands or the [submission controller](src/Modules/Forms/Controllers/SubmissionController.php) for HTTP requests. The controller handles provider events and subscription links before loading a form schema. [FieldValidator](src/Modules/Forms/Services/FieldValidator.php) checks submitted values, and [SubmissionService](src/Modules/Forms/Services/SubmissionService.php) coordinates storage, newsletter signup and mail delivery.

The receiver has no manager route. [The build tool](tools/form-receiver.php) links its Composer dependencies and gives Vite the PHP source and the files to watch. [Page Builder’s export helper](src/Modules/Forms/Scripts/formReceiver.js) replaces the single `__FORM_SCHEMA__` placeholder with the site’s base64-encoded JSON and writes `forms.php`. Deploy the exported file. The source entry alone has no site schema. Both CLI modes use capture by default and require `--allow-live` for live processing.

## Standalone builds and verification

[ModuleFiles](src/Core/Routing/ModuleFiles.php) enumerates trusted routes and components in a stable order. The development server uses Composer. The [PHP bundler](tools/bundle.php) expands the same declarations and literal view includes, resolves reachable classes through Composer and links each entry point independently. Runtime includes, autoloading and eval are excluded from the packaged programs.

For manager-only development features, wrap the relevant statements in `if (!\defined('FM_PACKAGED')) { … }`. The [build helper](tools/bundle-php.php) recognizes that exact PHP condition without an `else` or `elseif` in scripts, controllers and views before expanding includes and discovering classes. This keeps the development 404 view and local task runner out of the manager. The standalone form receiver has no `FM_PACKAGED` constant and skips this step.

Both entry points use the same build steps.

1. [Template processing](tools/template-markup.php) removes structural gaps and retains separators between inline elements. It protects raw text, preformatted content, SVG and quoted attributes. For static HTML fragments of 512 bytes to 32 KiB, the builder tries a single fixed-Huffman DEFLATE block. It uses the encoded result only when the entire replacement is smaller and both decoders reproduce the original bytes. Only bundles with compressed fragments include the [decoder](src/Core/Http/Markup.php). The selected view decodes its own fragments with native zlib or a bounded PHP fallback. Executable PHP and the receiver schema stay outside these payloads.
2. After expanding includes, [local variable shortening](tools/bundle-locals.php) uses PHP-Parser to identify function and method scopes. It preserves named arguments, parameter names, properties, globals and special variables. It skips scopes with nested functions, dynamic calls, variable variables or symbol-table operations such as `compact()`. Application code and templates at global scope keep their shared names.
3. [Symbol shortening](tools/bundle-symbols.php) assigns short namespace names independently for each standalone program after Composer resolves dependencies. Third-party namespaces, provider namespaces with transport overrides and namespaces referenced by literal class names retain their original names. The linker resolves class references and direct function calls within each block. It only adds an alias when the references save more bytes than the import costs. Public class and method names and parameter names stay readable. Internal namespace names may change between builds.
4. [Private member shortening](tools/bundle-members.php) handles final application classes with direct references through `$this`, `self` or `static`. It preserves constructor promotion, skips inheritance and traits, and leaves ambiguous names alone when it encounters dynamic access, callbacks or reflection. These transformations run on build inputs only. Neither standalone program needs an alias table, runtime loader or evaluation step.
5. The [PHP whitespace pass](tools/bundle-php.php) runs after linking. The build tokenizes the result again and checks every non-whitespace token’s type, bytes and line number against the input to that pass. A mismatch stops the build.

Run `npm run release` to type-check and build the browser assets, compile PHP and produce the ZIP and checksum. Vite writes a local asset inventory with hashes. The [packager](tools/release.php) verifies generated files against that inventory. The inventory stays out of the ZIP. Under `assets/{css,js,img}/`, the `fm-<name>.<16 hex digits>.<extension>` pattern identifies manager files for Apache caching and compression, workspace protection and staging exclusions. This lets the site share these directories without a runtime asset manifest. The editable media library remains outside fingerprinted browser assets.

Run `make test` for the standard checks. [ModuleStructureTest](tests/Unit/ModuleStructureTest.php) verifies ownership, autoloading, route policies and bundle coverage. [RouteParityTest](tests/Unit/RouteParityTest.php) compares clean and fallback URLs. [BundleTest](tests/Unit/BundleTest.php) checks dependency isolation for the manager and the exported receiver. [BundleSymbolsTest](tests/Unit/BundleSymbolsTest.php) executes compiled fixtures to check aliases, dynamic access and transport overrides. See the [README](README.md#development-setup) for local setup.
