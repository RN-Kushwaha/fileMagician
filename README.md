# fileMagician

A self-hosted file manager and code editor for shared hosting and local projects. Production runs on a single PHP host with prebuilt browser assets.

[Deployment](#deployment) · [Features](#features) · [Development setup](#development-setup) · [Audit and maintenance](#audit-and-maintenance) · [TODO](#todo) · [Support](#support) · [Credits](#credits)

## About the project

Browse your site's document root, edit source code in tabs, upload assets and open images in a separate editor. Changes go directly to the managed files. Each installation serves one trusted account and keeps credentials and recovery history outside the website.

## Deployment

### Shared hosting

Upload **`fileMagician.zip`** to an empty HTTPS site directory and extract it. Remove the uploaded archive and open the folder URL. On first launch, copy the one-time code from the private file shown on the sign-in page using your hosting file manager. Enter your email and password and select **Create account**. Subsequent visits show the regular sign-in form.

Install into a subfolder such as `public_html/filemagician/` to manage the existing files in `public_html/`. Setup defaults to the current site's document root. Choose **Browse folders** to pick a subfolder after entering the setup code, or use the same picker later in **Settings → Workspace**. Saves and uploads go directly to the selected workspace. See [workspace selection](DEPLOY.md#where-files-live).

For a separate editor hostname that can still manage your main site's files, follow the [shared-hosting subdomain guide](DEPLOY.md#install-on-a-separate-subdomain).

The code prevents a visitor from claiming a fresh installation. It expires after 30 minutes and is deleted after setup. The host needs PHP 8.4.1+ in the 8.x series and a writable private directory above its web root. No terminal, package manager, database or document root change is needed on a compatible host. See [DEPLOY.md](DEPLOY.md) for the exact steps, storage layout and upgrades.

### Build a release

On a build machine with Make, Node.js 22.12+ with npm, PHP with zlib, and Composer 2, run one command from the checkout.

```sh
make release
```

This installs the locked PHP and frontend dependencies, checks TypeScript, compiles the browser assets and produces **`dist/fileMagician.zip`** and **`dist/fileMagician.zip.sha256`**. Only upload the ZIP. The [PHP bundler](tools/bundle.php) combines the classes, handlers, templates and recovery command into one `index.php`. The manager and exported form receiver share a [PHP minifier](tools/bundle-php.php). The build shortens internal namespaces, eligible private members and local variables. It uses shorter imports for frequently referenced classes and PHP functions when the alias saves space. It also removes redundant whitespace and compresses large static HTML fragments. PHP executes the application directly. The packaged template decoder works with or without zlib. The [release builder](tools/release.php) checks the generated PHP syntax and packages the following files.

```text
fileMagician.zip
├── index.php      application and CLI recovery
├── favicon.ico
├── assets/
│   ├── .htaccess  cache and compression rules for manager files
│   ├── css/       single minified stylesheet
│   ├── img/       app logo and PNG icons
│   └── js/        app bundles, Ace, language bundles and workers
├── library/       editable Page Builder media
│   ├── .htaccess
│   ├── Products/
│   ├── Videos/
│   └── …
├── LICENSE.txt
└── THIRD-PARTY-LICENSES.txt
```

The release builder combines the license texts of the bundled browser dependencies and PHPMailer into `THIRD-PARTY-LICENSES.txt` inside the ZIP. Development builds skip this step. Packaged assets use an `fm-` prefix and a 16-character content hash, for example `assets/css/fm-style.<hash>.css`. The build links those filenames directly into PHP templates and browser scripts. Unchanged assets keep their URLs across releases, including PHP-only updates. The root `favicon.ico` remains available for browsers that request it automatically.

Edit the documented modules under `src/` and rebuild. The web server serves the static files directly. The ZIP excludes the source tree, package managers, tests, credentials, user files and history. The release needs no Composer installation on the server.

**Upgrading?** Back up your additions to `library/` and keep the private data folder and installation path stable. Follow the [upgrade notes](DEPLOY.md#backup-and-upgrade) before migrating an existing installation. The source checkout still uses `public/` as its development document root.

### Preview the release locally

Run `make preview` from the checkout. It runs `make release`, verifies the ZIP checksum and serves a fresh extraction at [http://localhost:8080/](http://localhost:8080/). For another port, use `FM_PREVIEW_PORT=8081 make preview` or set the port to `0` and open the address PHP prints.

1. Open the preview to generate a setup code. Copy the contents of `setup-code-*.txt` from the private directory printed in the terminal and create a test account.
2. Sign in, create a text file and use **Review & Publish** to verify a save. The preview captures mail locally and ignores existing fileMagician account, workspace and storage settings.
3. Press **Ctrl+C** to stop PHP and **delete the temporary account and workspace**. The ZIP and checksum remain in `dist/`. Run `make preview` again to pick up source changes.

Preview supports clean paths such as `/mail` and `/projects`. The PHP server uses HTTP on loopback. Test HTTPS and Apache `.htaccess` rules on a configured web server.

### Publish a beta release

Only maintainers who publish updates need signing keys. Site owners can follow [Install a signed update](DEPLOY.md#install-a-signed-update). The release key signs ZIPs. The offline recovery key authorizes a replacement release key. Both use Ed25519 through PHP Sodium.

#### Set up signing once

1. On a trusted machine, run the following from the checkout. Choose a new file outside the repository. Save the **printed public key** for the next step. Keep the seed file private.

   ```sh
   php tools/create-update-key.php "$HOME/filemagician-release.seed"
   ```

2. On an **offline** machine, use a trusted copy of this checkout. Confirm [tools/update-keys.json](tools/update-keys.json) is `null` for first setup only. Generate the recovery key once. In the second command replace `RELEASE_PUBLIC_KEY` with the public key from step 1. The recovery public key comes directly from the offline file.

   ```sh
   php tools/create-update-key.php "$HOME/filemagician-recovery.seed"
   php tools/authorize-update-key.php "$HOME/filemagician-recovery.seed" 'RELEASE_PUBLIC_KEY'
   ```

3. Transfer only `tools/update-keys.json` back to the publishing checkout. Review the two public keys against their printed values, generation `1` and the public authorization signature. Back up both seed files separately in encrypted storage. Verify the backups and keep the recovery seed offline. Never paste either seed into a command, commit, issue or chat.
4. In GitHub, open **Settings → Environments** and create [the release environment](https://github.com/RN-Kushwaha/fileMagician/settings/environments) named `release`. Restrict deployment branches to `main`. Add a required reviewer if you want manual approval before publishing. Protect changes to `main`, the signing tools, public record and workflow.
5. Under **Environment secrets**, add **`FM_UPDATE_SIGNING_SEED`** with the single base64 value in `filemagician-release.seed`. This is the only custom GitHub secret. Never upload the recovery seed. Remove any old repository-level copy of the signing secret after migration.
6. Commit the reviewed public record and merge it into `main`. Check **Actions → Publish beta release**. If setup finished after a failed run, start **Run workflow** on the updated `main` with `notes_tag` empty.

The [workflow](.github/workflows/release.yml) chooses the next beta patch version and tests the ZIP in a read-only job. The protected job checks the tested ZIP digest, signs it on a fresh runner and publishes `fileMagician.zip`, `fileMagician.zip.sha256` and `fileMagician.zip.sig` together. A push with the initial `null` record runs the checks and warns that publication is disabled. Manual publication requires setup. An invalid authorization or missing or mismatched signing seed blocks publication. A newer push can supersede an earlier build.

Each beta lists up to 50 non-merge commit subjects since the previous published beta, including direct pushes to main, with links to the commits and the full comparison. To preview the notes using local tags, run `git tag | php tools/release-notes.php v0.1.2`.

To fill in an older release, open **Actions → Publish beta release → Run workflow** on `main` and enter its tag in `notes_tag`. This updates only the description of a published bot release that still has the original install instructions. It preserves custom notes, tags and ZIP files. Leave the field empty for normal publishing.

Pushes limited to Markdown, tests, the release workflow or its notes generator do not trigger a release. To publish the current `main` commit manually, select **Run workflow** in GitHub Actions. A commit with a published beta tag is skipped.

#### Recover or rotate a release key

- **Lost local copy, no suspected disclosure** — GitHub can continue signing. Restore the encrypted backup. If the backup is unavailable, rotate the release key. GitHub does not provide a downloadable backup.
- **Suspected theft or exposure** — Pause publishing, revoke affected GitHub sessions and credentials, remove the compromised signing secret, audit workflow changes and published assets, and secure the publishing account first. Warn operators to pause updates until they can verify a trusted release independently.
- **Lost or exposed recovery seed** — Restore a known-safe backup if only the file was lost. Without a trustworthy recovery key, establish a fresh pair of keys and distribute a [manual upgrade](DEPLOY.md#manual-upgrade) through a separately authenticated channel. Existing clients reject replacement recovery keys.

For a release key replacement, start from the latest verified public record. Compare its generation and recovery public key with your offline records. Never reset it to `null`, reuse a retired key or issue competing records for the same generation.

1. Generate a fresh release key on a trusted machine with `php tools/create-update-key.php "$HOME/filemagician-release-next.seed"`.
2. On the offline machine, run `php tools/authorize-update-key.php "$HOME/filemagician-recovery.seed" 'NEW_RELEASE_PUBLIC_KEY'` with the newly printed public value. The tool verifies the previous authorization, retains the recovery key and advances the generation by one. No old release seed is needed.
3. Back up the new release seed, replace the environment secret, then merge the reviewed public record. Publish a newer beta and verify the three assets. Keep a copy of the new public record offline for the next rotation.

A trusted two-key installation can skip intermediate releases. It rejects older key generations **after** installing the new release. Rotation cannot revoke a stolen key on clients that have yet to upgrade or repair a compromised site. For suspected exposure, independently confirm the new release and generation before upgrading. Restore potentially affected sites from known-good backups and rotate exposed credentials.

## Features

### Files and folders

- Browse the site's document root or a selected subfolder. Pick a workspace during setup or switch folders later in **Settings → Workspace**.
- Use the collapsible, resizable explorer alongside list, grid, and column views. Expand and collapse folder branches, and show or hide hidden items across the file browser.
- Search loaded folders from the explorer or filter the current folder. Sort by name, size, modification time, or type, and filter by file type or extension.
- Open **Search workspace** with Ctrl+P or Cmd+P. Search names and paths or find literal text across eligible workspace files. Review diffs and stage multi-file replacements in the Publish queue.
- Use a `.filemagicianignore` file at the workspace root or in subfolders to skip project-specific paths during workspace search. Each line is a filename or path glob. Lines starting with `#` are comments. Search skips hidden files, dependency folders, and common secret filenames.
- Download workspace files as a ZIP. **Backup & verify** can test a ZIP restore in a disposable private folder without changing the live workspace.
- Select files with clicks, keyboard shortcuts, or touch. Select all, toggle individual items, or select a range. Inspect the current selection in the bottom bar.
- Create, rename, copy, cut, paste, move, and delete files and folders. Download individual files or package selected items into a ZIP. Drag selected items onto folders, breadcrumbs, or parent navigation to move them after confirmation.
- Upload batches with the file picker or drop files onto the current destination, including while an editor is open.
- Inspect file sizes, types, modification times, permissions, folder counts, and image dimensions. Resize columns or reset their widths.
- Change permissions on a single file or folder using a three-digit octal mode when the host permits it.
- Open files and folders through clean URLs on hosts with rewriting. Refresh in place and use browser Back and Forward to revisit locations.
- Copy a browser link, workspace-relative path, or absolute server path from the explorer, breadcrumbs, editor tabs, and supported preview menus.
- Bookmark files and folders in the sidebar, or reopen recently viewed items from **Server → Recent files**.
- Create ZIP archives from selected files and folders. Extract ZIP and TAR, decompress TAR.GZ, and unpack SQL.GZ dumps.

### Code, documents, and media

- Edit PHP, HTML, CSS, JavaScript, TypeScript, SQL, JSON, Markdown, and other text formats in Ace tabs with syntax highlighting and language-specific validation where supported.
- Keep open tabs and pending edits when files move or change names. Find and replace text, undo and redo changes, and customize the editor theme, font size, wrapping, indentation, and line display.
- Use the editor status bar to change the current tab's indentation width, line endings, or save encoding. UTF-8 and BOM-marked UTF-16 LE/BE files are detected when opened; other legacy encodings are not supported. Changing encoding takes effect when the file is saved.
- Protect text and image saves with revision checks so competing edits do not silently overwrite each other.
- Use **Drafts** in the explorer to enable recovery in the current browser for this workspace. Recover text drafts after reopening fileMagician. Sensitive paths and large drafts are skipped, and saved drafts expire after seven days.
- Compare an editor draft with the current file when a revision conflict occurs. Combine non-overlapping edits automatically or edit the merged result before saving.
- Save text edits immediately in local development. On shared hosting, **Review & Publish** groups staged text edits and Explorer uploads in one queue. Review text diffs and upload destinations, publish the batch, or roll it back from the queue.
- Edit Markdown with a live side-by-side preview or switch to the full-width source editor. Preview formatted JSON and filter its lines without changing the source.
- Edit CSV in a paginated grid or synchronized source view. Add rows and columns directly in the grid.
- Preview DOC, DOCX, XLS, and XLSX locally. Browse worksheets and save or download editable copies of document text or spreadsheet values. See [Office format limits](#preview-and-integration-limits).
- Preview supported PDFs, images, audio, and video in the browser. Load image thumbnails as they approach the viewport and start audio or video on demand.

### Image editor and reusable assets

- Open a photo, simple SVG, or editable project in the Fabric.js editor. Use the left asset library, canvas, and right inspector with **Properties**, **Image**, and **Export** panels.
- Zoom and fit the canvas, crop while retaining the editable scene, rotate or flip the image, and apply filters such as grayscale, sepia, invert, and blur.
- Draw with pen, dashed, or highlighter brushes. Add text, watermarks, image overlays, and vector shapes. Edit text on the canvas or in the inspector.
- Move, resize, rotate, recolor, and change layer opacity. Reorder, duplicate, hide, lock, or delete layers. Group and ungroup layers from the context menu or with keyboard shortcuts.
- Search and filter over 500 icons and 300 shape presets, along with single-layer text styles and editable components. Browse shape finishes together or switch to outline, tinted, solid, or bold. Components include multi-layer typography layouts, banners, cards, mockups, diagrams, charts, and social graphics.
- Grade raster images with live tone sliders and preset looks. Adjust brightness, contrast, saturation, warmth, blur, grayscale, sepia, and hue. Editable project copies keep the tone settings.
- In **Image → Replace image color**, use the eyedropper to sample the raster layer or choose the source swatch directly. Choose a replacement, adjust tolerance, and apply it. Zero tolerance matches the exact source color. Editable project copies retain the adjustment for later edits, removal, or undo during a session.
- Import PNGs and simple SVGs into the reusable **Icons** library. SVGs insert as editable vector groups.
- Save text styles with editable placeholder text, or save selected layers and groups as components with their artwork and arrangement intact. Find both under **Saved** in the library.
- Undo and redo edits, save to supported PNG, JPEG, and WebP files, download a PNG, or export SVG. Save, download, and reopen layered `.fm.json` project copies.
- Resize and optimize a separate PNG, JPEG, or WebP copy with proportional sizing, quality controls where supported, and an encoded-size preview.

### Page Builder media library

Open **Page Builder → Media** to search for an image or video by name or folder. Filter by collection and media type. Click or drag a card onto the page. The inspector also lets you choose a logo, gallery image, video or poster.

In the extracted ZIP, **Installation** uses `library/` beside `index.php`. Add files to a starter category such as `library/Products/blue-chair.webp` or create a new one such as `library/Clips/Tours/shop.mp4`. Subfolders become categories automatically. No rebuild or registration is needed.

Page Builder caches each collection privately for five minutes. Explorer changes clear the affected cache as soon as files are written or published. After an external upload, click **Refresh library** to rescan immediately. Otherwise, the next load after expiry picks up the changes.

**Project** uses `library/` in the selected workspace. Publish staged uploads before refreshing. If the workspace and installation share a root, the files appear once under **Installation**. **Shared** uses a [private folder outside the web root](DEPLOY.md#page-builder-media-folders) across projects.

Drafts reference the selected files, so keep their names and locations stable. The exported site ZIP includes local media used by the pages and works independently of the manager.

### Page Builder forms on shared hosting

1. Add a **Contact form** or **Newsletter signup**. In the block inspector, click or drag fields into the form. Set unique submission names, required fields, choices, text lengths and numeric limits. **Show field when** makes a field depend on a checkbox, radio group or dropdown. You can also enable **Newsletter signup** in a shared footer.
2. Choose **Send submissions to → PHP inbox on my host** and set the success message. **External URL** remains available for existing services. An empty external URL disables submission. Preview never sends data.
3. Export the site ZIP and upload the whole site, including `forms.php`, to a PHP 8.1+ host with `pdo_sqlite`. Keep the site in a separate folder from the fileMagician application. The handler needs permission to create a private folder beside the web root. SQLite runs inside PHP without a separate database server. Test a real submission after deployment.
4. Open **Page Builder → Form inbox** in fileMagician on that host. The deployed folder must be inside the workspace and the configured public document root. Enter its workspace-relative path or leave it blank for the workspace root. Use the deployment guide if the editor runs on a separate subdomain. Read, mark or delete submissions there. **Download newsletter emails (CSV)** includes unique addresses from the first required, always-visible email field of each retained newsletter signup across all pages. Contact emails are excluded. This historical export includes unverified signups. For verified lists, configure [newsletter consent and subscribers](DEPLOY.md#newsletter-consent-and-subscribers) and export active subscribers from Mail.

Mail and forms share one private `mail.sqlite` database per deployment. Enable `pdo_sqlite` for the manager, receiver and any CLI worker. [Upgrading an existing site](DEPLOY.md#configure-mail-for-an-exported-site) starts with an empty database and leaves previous data untouched. The database key follows the absolute deployment folder. Redeploying to the same path keeps the inbox. Use **Download backup** and **Restore backup** to move submissions to a new deployment. Use **Mail** to [configure delivery and backups](DEPLOY.md#configure-mail-for-an-exported-site), [design templates and test form actions](DEPLOY.md#design-email-and-configure-form-actions), or [manage conversations and mailboxes](DEPLOY.md#conversations-and-connected-mailboxes). Deleting a draft does not delete submissions. The handler accepts up to 128 KiB per request, eight submissions per minute per client address, 120 per minute per site and 5,000 stored submissions per site. When full, export needed data and delete old entries to resume collection.

### Staging and releases

In **Projects**, choose **Staging & releases** next to a writable project or use its project menu in Explorer. The Projects sidebar shows the active project, its access mode and its staging copies. Choose a copy to see its changes. Release history belongs to the selected project. On installations with a default workspace, you can also open its releases from the Projects sidebar without saving a project first.

Review the source snapshot, disk estimate and exclusions before creating an isolated copy. Edit it with its own history, checkpoints and Trash. Compare against the base and live files, review conflicts, then confirm a file release. Release history supports file rollback and recovery from interrupted publishing.

[Host setup and recovery](DEPLOY.md#staging-and-releases) covers private storage, protected preview URLs and optional directory switching for static sites. Copying a folder does not isolate databases, jobs or external services.

### AI assistant

Open **AI assistant** on a staging copy or from its editor banner. Connect your own OpenAI, OpenRouter or Gemini account, choose a model, then select saved files or line ranges. **Preview request** shows the exact instructions and input before anything is sent. **Explain only** returns text. **Propose edits** lets you review a diff and apply checked changes to staging with a checkpoint. Publishing remains a separate action.

See [provider setup and privacy](DEPLOY.md#ai-assisted-staging), [local checks](DEPLOY.md#local-test-and-build-tasks) and [database isolation](DEPLOY.md#database-isolation-checks) before working on a real site.

### Source control, recovery, and activity

- Track workspace changes, review text diffs, and save checkpoints for selected files. Browse checkpoint history, compare two checkpoints, and restore files from saved revisions.
- Store checkpoints in a private Git repository when supported or use private, deduplicated file history on hosts without Git.
- Recover overwritten revisions or deleted items from **History**, **Versions**, and **Trash**. Search by path, filter by date, compare text revisions, restore a copy, or purge it. The [recovery command](DEPLOY.md#optional-command-line-recovery) is also available.
- With optional SQLite, search application activity, errors, and sign-ins. Review recent devices, revoke sessions, inspect storage usage, and configure log retention.
- Use file-based recovery without SQLite. In that mode, bookmarks and recent files stay in the current browser.

### Database, server, and terminal

See the [database gap analysis and delivery status](DATABASE_ROADMAP.md) for differences between engines and remaining work.

- Manage MySQL, MariaDB, PostgreSQL and SQLite connection profiles in the optional **Database** workspace. Test, search, pin, edit, and remove saved connections. See [database setup](DEPLOY.md#optional-database-workspace) for host requirements.
- Browse tables in tabs with pagination, column sorting, and filters. Run multiple SQL statements with a separate result tab for each statement and review query activity in the console.
- Write SQL with syntax highlighting, table and column suggestions, selection formatting and a plain-text fallback.
- Use **+ Table** to design columns, primary keys, foreign keys, unique constraints and checks. Review the generated SQL before applying it.
- Use **Export all pages** on a query or **Transfers** for filtered table exports, resumable CSV and JSON Lines uploads, reviewed append-only imports, multi-table data backups and SQLite recovery to a new file. [Restore requirements and transfer limits](DEPLOY.md#table-design-and-data-transfers) apply.
- Open **Admin → Recovery** to inspect backup coverage, save a native archive or restore SQLite to a new file. With a [dedicated recovery server](DEPLOY.md#rehearse-a-native-server-restore), verify a fresh copy of a MySQL, MariaDB or PostgreSQL database before rehearsing a schema change.
- Use **Schema → Model tables** to draft related tables, save or import an editable model and export SQL without changing the database.
- Open **Admin** for live activity, slow-query alerts, lock information, grants and schema comparisons. Generate and download additive migration SQL. Account changes require [administrator configuration](DEPLOY.md#database-administration).
- Use **Save query** or **Chart** to build a [query library and dashboards](DEPLOY.md#saved-queries-and-dashboards). Share live filters, set fixed schedule values, refresh cards on a timer and compare page previews with full-query database totals. Administrators can enable [scheduled reports and timing history](DEPLOY.md#optional-monitoring-and-scheduled-reads).
- Use **Admin → Catalog** for views and cross-table search, **Health** for statistics and maintenance and **Object plans** for new views, data copies and script previews. See [recovery and native backups](DEPLOY.md#recover-into-an-empty-destination) before making changes.
- Run grouped reports with named parameters, common table expressions, window functions and multiple joins. Page through results or request cancellation of a running editor read.
- Build two-table queries from foreign keys or manual matches. Review the generated SQL, inspect the native query plan and open the query in a new tab.
- Explore value distributions in a result, filter to a group and export the displayed rows as CSV or JSON. Reopen statements from history without rerunning them.
- Preview SQL `INSERT`, `UPDATE`, and `DELETE` against InnoDB, PostgreSQL and SQLite tables, review the pending statements together, and apply them as one transaction. Update previews show current and proposed values.
- Inspect triggers in **Objects**. MySQL, MariaDB and PostgreSQL also support procedure execution with IN parameters and cursor inspection. MySQL and MariaDB support scheduled events.
- Edit object SQL bodies and compare the current and proposed definitions side by side. Apply supported trigger changes on MariaDB, PostgreSQL and SQLite, procedure changes on MariaDB and PostgreSQL, and event changes on MySQL and MariaDB.
- Insert, edit, duplicate, and delete rows from the Data grid using the database account's write privileges. Row links reopen the form for a primary key.
- Open the **Server** page to inspect PHP configuration, extensions, server time, and hosting limits. Edit supported per-directory PHP directives on compatible CGI and FastCGI hosts.
- Use the workspace terminal for file navigation and operations. Use the optional **System** terminal for a local development shell or a configured hosting provider.
- Type directly into the terminal, rename tabs, split or resize panes, toggle fullscreen, and adjust font size. Workspace panes keep their own working directory, input, and command history, with completion and keyboard shortcuts.

### Setup, account, and interface

- On Mail lists, Projects, Release history and Server Activity, select a column heading to sort. Drag a divider to resize or double-click to fit the visible rows. With keyboard focus on the divider, use the left and right arrow keys to resize or Enter to fit. **Choose columns** shows, hides or resets optional columns. The browser remembers the layout separately for each table.
- Deploy a release ZIP to compatible shared hosting and create the installation account through a one-time web setup. Credentials can also be managed through the PHP environment.
- Sign in with **Remember me**, reveal the password while typing, or reset a setup-managed password with a one-time backup code or a code from a private recovery file.
- Protect account sessions with HTTPS on hosted installs, login throttling, idle and absolute expiry, and session revocation after credential changes. File-changing requests require sign-in and CSRF checks.
- Stay signed in while working in the code editor, image studio, or database workspace. Standard sessions expire after one hour idle or eight hours total. A two-minute warning lets you extend an idle session. If the session ends, sign in in a new tab and return to the original tab to save your edits.
- Open profile and account controls from the title bar. Switch light or dark mode, pick an accent color, and choose date and time formats.
- Use the default workspace, file editor, image editor, and database tools without creating a project. Save projects when you want separate workspace tabs with readable links.
- Set an approved project to **Local**, **Live**, or **Read-only**. The editor shows the project and its root. Read-only projects reject workspace changes on the server.
- See how many recovery codes remain under **Settings → Backup codes**, also accessible from the Profile menu. Generate or replace a set after signing in again.
- Configure the workspace, code editor, image editor, Markdown, JSON, source control, and keyboard shortcuts in the Settings slide panel. Open directly to a Settings section through its URL.
- Use responsive views, keyboard-accessible controls, inline confirmations, loading placeholders, and stacked notifications with individual dismiss controls and progress indicators. Transitions respect reduced-motion settings.
- Build the production ZIP and checksum with `make release`. The ZIP contains one bundled PHP entry point, compiled browser assets, the editable media library and license notices.

## Feature guides

### Password recovery

For an account created through setup, choose **Forgot password?** and enter an unused registration backup code. You can also find the randomly named recovery file in the indicated private folder and use its first line within 30 minutes. A successful reset consumes the code and revokes prior sessions. For environment-managed accounts, update the password hash in the hosting configuration.

### Activity and history

Use the settings icon to choose tool preferences. **Date & time** controls the date order and 12- or 24-hour clock across file details, history and server information. File and history dates use the browser time zone; server time uses the server’s configured time zone. These preferences are stored in the browser. JSON files offer a formatted preview with a line filter. The preview does not modify the source and is limited to 512,000 characters. Tool preferences are kept in the browser. Code editor preferences also sync through SQLite when available.

Choose **Server → History** in the sidebar or press **Ctrl+Shift+H**. File-only and SQLite modes support the same recovery tools.

To bookmark a file or folder, open its Explorer actions menu and choose **Bookmark**. The **Bookmarks** tab in the left sidebar lists your saved paths. Select a path to open it, or select the X beside it to remove the bookmark without deleting the file or folder. Bookmarks are also available under **Server → Bookmarks**.

- **History** combines retained versions and deleted items, newest first. **Versions** and **Trash** show each kind separately. Search by path or filter by date.
- **Compare** displays saved and current UTF-8 text up to 512 KiB side by side. **Restore** requires a free name in the original parent folder and consumes the stored copy. **Purge** permanently deletes the stored copy. Restored and purged entries leave this list.

**SQLite is optional for the editor.** New installations use `state/users.sqlite` for the sign-in email, password hash and backup code hashes when PHP has `pdo_sqlite` and both manager databases are writable. The same database stores editor preferences, bookmarks, recent files and recovery indexes. `state/system.sqlite` holds application settings, workspace and project choices, sign-in and recovery limits, sessions and logs.

Without SQLite, setup saves the account and application settings as private JSON outside the web root. Set `FM_SQLITE=0` before setup to choose this mode. Existing file accounts stay in place. There is no automatic data import. **Settings → Storage** shows the active stores and lets you change the application time zone unless the server manages it.

Back up the private state directory, including `storage-mode`. An installation that selected SQLite needs those databases to sign in. If storage fails, restore access to the original files and PHP extension. See [storage and recovery](DEPLOY.md#optional-activity-storage).

- **Activity**, **Errors** and **Sign-ins** support search by path, operation, IP or result code and a date range. These records cover app requests. Direct hosting-panel changes and external terminal commands are outside this log.
- **Sessions** shows recent devices and lets you sign out another session.
- **Recent files** lists up to 100 paths. Choose **Bookmark** to keep a shortcut. Editor settings are saved across browsers when changed.
- **Recent changes** lists up to 10 recently saved images in the current workspace. Choose **Open in Image Editor** to resume editing.
- **Settings → Storage** (`settings/storage`) shows size, reusable space, module counts and last cleanup for each database. Select **Mail & forms** and enter a site folder to inspect its independent `mail.sqlite`. Set retention, run cleanup, create private snapshots, check integrity or compact a database. See [backup and retention](DEPLOY.md#optional-activity-storage).
- **Storage & account** shows usage, sets activity log retention and lets locally managed accounts change their credentials. Environment-managed credentials are read-only here.

Without SQLite, recovery reads private metadata files directly. **Recent files** and **Bookmarks** save paths and timestamps in this browser's local storage. Clearing site data removes these lists. They do not sync across browsers, and their contents are separate from the SQLite lists. Editor preferences stay in the browser. Setup, sign-in, rate limiting, file operations, the editor and [CLI recovery](DEPLOY.md#optional-command-line-recovery) still work. To test this mode, run `FM_SQLITE=0 make dev`. Switching modes requires a new sign-in. See [private activity storage](DEPLOY.md#optional-activity-storage) for backup and retention details.

### Image editor

Select a photo and choose **Edit Image**. For a saved SVG or `.fm.json` project, choose **Image editor** from its source tab. Save any source changes first. The studio reads the file on disk.

Choose **New image** in the workspace or **New canvas** in the image editor to start from scratch. Enter the width and height in pixels, then keep the transparent checkerboard preview or choose a solid color. Change the background later in **Size → Canvas background**. Transparent areas stay transparent in the PNG. Add a dimension label for a placeholder. When you click **Save PNG as…**, enter the destination folder and filename in the workspace. The address updates to the saved image and subsequent saves update that file. New images in Live projects go to the Publish queue and can be reopened from **Server → Recent changes** before publication. Use the download button to save a PNG on your computer.

- Search across shapes, typography, icons and components in the left sidebar. The **+** beside the library tabs imports an SVG shape on **Shapes**, opens the icon and image import menu on **Icons**, opens the text composer on **Text**, or saves the selection on **Components**. Use **Icons → + → Import reusable icon** to reuse PNGs or simple SVGs across images in this browser. PNGs are resized to fit within 512 × 512. SVG icons are placed as one vector group. Choose **Ungroup** to edit the individual shapes or text.
- The right inspector keeps the layer stack above **Properties**, **Grade**, **Size**, **Tools**, and **Export**. Use the left library to add layers, including images via **Icons → + → Add image to canvas**. Drag an object to move it, use its handles to resize or rotate it, and Shift-click for multiple selection.
- Use **Text → +** to compose text or a watermark in the left sidebar. To reuse an existing layer's formatting, choose **Save text style** on that layer and name the preset in the library. Use **Save as component** on one or more layers to keep the original artwork and text together. Find your presets under **Saved** in the **Text** and **Components** library tabs. Presets are stored in this browser and can be added to other images.
- Add a watermark, an image overlay, rectangles, ellipses, triangles, lines or arrows. In **Draw**, choose a brush preset or set the style, width and color yourself. Escape returns to selection.
- In **Shapes → Connectors**, add a straight, elbow, curved, or arrow connector. Drag square handles to move bends and round handles to shape curves. Click **+** on a segment to insert a bend. Drop an endpoint near an object edge to attach it, or hold Alt to place it freely. In **Properties**, switch between straight and curved segments or choose heads for either end.
- Choose **Crop** in the image titlebar. Pick a shape in the inspector, including rounded rectangle, ellipse, diamond, triangle, hexagon, and star. Drag to mark an area, then move it or resize it with the handles. You can also enter the width, height, and X/Y position in pixels. Press Enter or choose **Apply crop** when ready. Escape cancels the selection. Shaped crops preserve transparency around the outline. Saving a shaped JPEG creates a PNG copy.
- Multi-part shapes, components and SVGs appear as one layer. In **Layers**, Shift-click a range or Ctrl-click (Cmd-click on Mac) individual layers, then right-click and choose **Group**. Choose **Ungroup** on a grouped layer to edit its parts. Use Ctrl+Alt+G to group and Ctrl+Alt+Shift+G to ungroup, with Cmd in place of Ctrl on Mac. Groups are saved with projects and support Undo.
- Drag the divider below **Layers** to resize the list, or focus it and press the Up or Down arrow. The editor remembers the height in this browser. Select one or more layers and use Ctrl+C and Ctrl+V (Cmd+C and Cmd+V on Mac) to copy and paste editable layers in the same editor tab.
- **Crop**, **Rotate** and **Flip** preserve the editable scene. Undo and redo cover up to 20 changes. **Save** writes a flattened image to the workspace and keeps the editable layers in private storage for reopening. **Save project copy** creates a portable layered `.fm.json` file. Use **Download project** and **Open project** for local copies.
- **Shapes → +** imports SVG files with simple paths, shapes and plain text. Scripts, links, embedded images, stylesheets and complex SVG features are unsupported. **Export SVG** can include raster layers. Keep a project copy for reliable re-editing.

**Privacy and recovery** — Project and SVG files can include hidden layers and pixels outside the crop. Share a flattened PNG when those details must stay private. Save before closing or reloading the browser. The app uses inline decisions for discarding edits and deleting files. It does not request a browser exit prompt.

### Source control

Open **More → Source control** to compare files on disk with the latest checkpoint. Select the files you want to include, enter a message and choose **Save checkpoint**. The first checkpoint establishes the baseline for the selected files. **Refresh** picks up saved edits made through the editor, SSH or SFTP. Select a filename to review added and removed lines for UTF-8 files up to 1 MiB per version, or the size change for other files. Long diffs open on the page containing the first change. Use **Previous** and **Next** to review the rest. Renames appear as a deletion and an addition. Tracking covers file contents and paths. Hidden entries, symbolic links, `node_modules`, `vendor`, and files ending in `.log`, `.env`, `.pem`, `.key`, `.p12` or `.pfx` are excluded.

Open **Checkpoint history** to browse checkpoints by message and time. Select a checkpoint to see the files it added, modified or deleted compared with its parent. Select a filename for the diff, or expand **Unchanged files** to find another file saved in that checkpoint. **Restore this file** writes the saved contents to the workspace after confirmation. For a deletion, **Restore version before deletion** retrieves the file from the parent checkpoint. Replaced files also appear in recovery history. You can review the restored workspace and save a new checkpoint.

In **Checkpoint history → Compare checkpoints**, choose a **From** and a **To** checkpoint. The list shows files added, modified or deleted between those two saved states. Select a file to review its diff. Use **Load older checkpoints** to add earlier entries to both selectors. The initial comparison runs from the previous checkpoint to the latest.

Checkpoints use a private local Git repository when PHP can run Git 2.29 or newer. On shared hosts without Git, manifests reference SHA-256-addressed 256 KiB chunks. Identical chunks are stored once across files and checkpoints. Inserting bytes near the beginning of a file can shift chunk boundaries and increase storage. Both backends use the workspace’s private history directory and storage quota. Back up this directory with the workspace. Each workspace continues using its original backend across hosting changes.

### Server and terminal

Open **Server** from the workspace sidebar for the PHP report, activity, history and account records available on your installation. The report requires sign-in and omits request headers, environment variables and settings with credential-related names. On supported CGI and FastCGI hosts, editable directives can be saved to a marked section of the application's per-directory configuration file. PHP may cache that file and the host may override a value. Compare the saved override with the effective value after the displayed cache interval. Extension installation and server-wide configuration require hosting access.

**Settings** opens in a wide slide panel over the workspace or Server. At the workspace root, `settings/appearance` opens Appearance. Over an open file or another page, `?settings=appearance` keeps that page in place. Reloading reopens the panel. **Server** opens as a full page in a separate browser tab.

The terminal icon opens a workspace prompt in the current folder. Run `help` to list commands. Try `pwd`, `ls`, `cd "my folder"`, `cat README.md`, `open README.md`, `mkdir notes`, `touch notes/today.md`, `cp notes/today.md notes/copy.md`, `mv notes/copy.md notes/archive.md` or `clear`. Use the arrow keys for history. The prompt calls authenticated workspace operations. Use the host's terminal or your local terminal for system commands, package installation, Git and SSH.

Type directly at the colored prompt. Run `pwd` to check the current folder, `ls -la` to include file sizes, and `cd /` to return to the managed root. Paste inserts text for review. Press Enter to run it.

Drag the top edge of the terminal to adjust its height. Drag the separator between panes to resize them or double-click it to reset the split. Double-click a tab to rename it. The tab ribbon includes the **Workspace** and **System** switch when a System terminal is available. Use the zoom icons to change the text size across Workspace and local System panes. The size persists in this browser. Narrow windows put the zoom, split and hide controls in **More terminal controls**. Hosted terminals use their provider’s font settings.

The minus icon hides the whole panel and preserves its contents. The far-right × closes all tabs. Closing a tab or reloading the page discards its local history.

#### Keyboard shortcuts

Use the keyboard icon for a quick reference. Terminal shortcuts apply while the workspace prompt has focus. Browser and operating system shortcuts can take priority. Use the toolbar icons when a shortcut is unavailable.

| Action | Keys |
| --- | --- |
| Toggle explorer outside the terminal | Ctrl+B |
| Show or hide terminal | Ctrl + backtick |
| New terminal tab / rename | Alt+T / F2 |
| Change tab | Alt+1 through Alt+9 or Ctrl+Page Up / Page Down |
| Split right / split down | Alt+D / Alt+Shift+D |
| Cycle panes / close pane | Alt+Arrow / Alt+W |
| Toggle fullscreen | Alt+Enter |
| Increase, decrease, or reset terminal font size | Ctrl or Cmd with +, −, or 0 |
| Complete command or path | Tab / Shift+Tab |
| Browse history / search backward for typed text | ↑ ↓ / Ctrl+R |
| Start / end of line | Home / End or Ctrl+A / Ctrl+E |
| Cut to start / end / previous word | Ctrl+U / Ctrl+K / Ctrl+W |
| Restore cut text / transpose characters | Ctrl+Y / Ctrl+T |
| Copy selection / paste | Ctrl+Shift+C / Ctrl+Shift+V or Cmd+C / Cmd+V |
| Cancel input / clear screen | Ctrl+C / Ctrl+L |
| Close empty prompt | Ctrl+D or `exit` |

#### System terminal

Run `npm ci` after updating the dependencies, then start `make dev`. Open [the local workspace](http://127.0.0.1:8000/), sign in and choose **Terminal → System**. It opens a new interactive shell starting in the managed workspace. Run Git, Composer, npm or other tools installed for your account. A new tab or split starts a separate shell. Close its pane to disconnect, or press Enter after exit to reconnect.

The local shell runs with the permissions of the account running `make dev`. File changes made from the shell bypass fileMagician’s history and locks. Set `FM_DEV_TERMINAL=0` to disable it in development. If your platform needs to compile the native PTY dependency, install the toolchain required by [node-pty](https://github.com/microsoft/node-pty#dependencies) and run `npm rebuild node-pty` after builds that use `npm ci --ignore-scripts`.

Hosted installations default to the **Workspace** prompt. See [shared-hosting terminal setup](DEPLOY.md#optional-system-terminal) to enable a separately authenticated browser terminal.

### Preview and integration limits

- **Images** can be cropped, rotated, flipped, annotated, filtered and downloaded as PNG. In-place saves support PNG, JPEG and WebP. Download a PNG copy when editing other formats.
- **Projects** support 500 layers and 32 megapixels of combined raster content. Workspace projects are limited to 16 MiB and local imports to 64 MiB. Host upload limits also apply. SVG import accepts up to one million characters and 500 elements.
- **Optimize** shows the encoded size before saving or downloading a separate image. Set the width to resize proportionally. Adjust quality for JPEG and WebP, or choose lossless PNG. JPEG uses a white background. Support for export formats depends on the browser.
- **Markdown and CSV** previews support up to 512,000 characters. The grid allows 5,000 rows and 128 columns. Editing a cell can normalize CSV quoting. The source view remains available for larger files. HTML and remote images stay inactive in Markdown previews.
- **Office files** open on this device. Select **Edit a copy** to save to the workspace or download a new file. DOC and DOCX export as plain paragraphs in a new DOCX. XLS and XLSX export displayed values from all sheets as text in a new XLSX. Layout, graphics, formulas, cell types, macros and formatting are not preserved in edited copies. The original stays untouched. Use its download link for full-fidelity editing.
- **Office limits** include 8 MiB per input, 24 MiB of declared ZIP expansion, 32 worksheets, 5,000 rows and 128 columns per sheet, and 100,000 cells overall. Word text extraction is best effort, including Word 97–2003 DOC. Password-protected, unsupported or oversized documents remain downloadable. PDF, supported audio and video use the browser viewer.
- **ZIP creation** accepts up to 5,000 entries and 256 MiB of inputs, with a 50 MB output cap. Choose an unused name. The normal file import rules still apply when extracting an archive.
- **Limits** include 16 MiB per editable text or image file, 12 megapixels per image, 50 MB per upload, 20 files per batch, 256 MiB per archive expansion and a default 1 GiB combined data and history budget. Imports accept [supported filename extensions](src/Modules/Files/Services/Workspace.php) and reject hidden filenames.

## Project structure

fileMagician is a modular monolith. Each feature owns its source files. The production manager remains a single PHP entry point with prebuilt assets. See [Architecture](ARCHITECTURE.md) for module conventions and how to extend the build.

| Location | Contents |
| --- | --- |
| [public/](public/) | Development web root. One entry point, `index.php`, and the generated `assets/` directory |
| [library/builtin/](library/builtin/) | Trusted starter images and videos grouped by category |
| [src/Core/](src/Core/) | HTTP and CLI entry logic, routing, security, configuration and private storage |
| [src/Modules/](src/Modules/) | Feature modules with their own routes, controllers, services, views, scripts and styles as needed |
| [PageBuilder](src/Modules/PageBuilder/), [Forms](src/Modules/Forms/) and [MediaLibrary](src/Modules/MediaLibrary/) | Editing, form processing, standalone site export and runtime media discovery |
| [Mail](src/Modules/Mail/) | Inbox, subscribers, campaigns, templates, mailbox and delivery providers |
| [src/Shared/](src/Shared/) | Reusable view components, browser helpers and common styles |
| [storage/files/](storage/files/) | Optional private local workspace. Git ignores managed files and account state. |
| [tests/](tests/) | PHPUnit unit, HTTP, release and browser tests |
| [tools/](tools/) | Local launcher, PHP bundler and ZIP builder |
| `dist/` | Generated deployment ZIP and checksum |

## Development setup

With the dependencies installed, run `make dev` from the project root. It checks TypeScript, builds the frontend, then starts PHP at [http://127.0.0.1:8000/](http://127.0.0.1:8000/). If there’s no account, choose your email and password and save the backup codes shown during setup. The loopback development server needs no setup code. Your account persists in `storage/state/` by default. On later runs, sign in with your email and password. If you forget your password, use a backup code or open the recovery-code file in the private directory shown on the reset page. Open **Settings → Backup codes** to manage backup codes.

To use a different loopback port, run `FM_DEV_PORT=8080 make dev`. Valid ports range from 1024 to 65535. For [local staging checks](DEPLOY.md#local-test-and-build-tasks), `FM_DEV_TASKS` can supply the JSON object keyed by live project path in place of the `tasks` setting in `storage/dev.json`.

Vite watches the frontend modules in [src/](src/) and the PHP files used by the exported form receiver. It rebuilds when you save changes. Refresh your browser to see them. Press **Ctrl+C** to stop both PHP and Vite.

### 1. Install the dependencies

Use PHP 8.4.1 or newer in the 8.x series and Node.js 22.12 or newer with npm. Use a current browser with support for popovers and CSS container queries. PHP needs sessions and Fileinfo. Enable ZIP, Phar and zlib for archive support. The editor reads text files up to 16 MiB. Uploads are limited to 50 MB per file and PHP’s configured request limits. Install GD for resized thumbnails. Install Composer 2 and keep the PHP CLI on your build machine’s PATH.

Run `composer install` with development dependencies. The source checkout uses Composer’s autoloader. Both builds use `nikic/php-parser` to discover PHP dependencies, including PHPMailer. The deployed manager and exported form receiver run without Composer or a vendor directory. The locked PHPUnit 13 test dependency requires PHP 8.4.1, and the application uses PHP 8.4's driver-specific MySQL PDO constants. Older PHP versions are not currently supported or tested.

```sh
git clone https://github.com/RN-Kushwaha/fileMagician.git
cd fileMagician
npm ci
composer install
```

Repeat the install commands when lock files change. For a standalone build, run `npm run build`. It checks TypeScript and regenerates `public/assets/`. For deployment use `make release`.

#### Browser assets

Vite minifies the stylesheet and application JavaScript. The manager and image editor share one API module. Fabric.js loads with the image editor and xterm.js loads when you open the terminal. Office and text preview tools load on demand. The Office worker starts only for a supported document. Ace loads when the first editable file or new text tab opens, and syntax highlighting loads its language bundle on demand. Plain text is built in, and the PHP parser stays separate from the other languages. Each language bundle includes identical Ace module definitions only once. Seven validation workers load individually when their modes need them.

The editor defaults to **Match application** and switches between Eclipse and Monokai. Choose Eclipse, Monokai or TextMate explicitly to keep the editor theme independent.

Vite compiles [style.scss](src/Shared/Styles/style.scss) into one minified `assets/css/style.css`. Vite discovers each module’s `Styles/index.scss` automatically. Use `@use` in that file to load the module’s partials in order. See the [stylesheet conventions](ARCHITECTURE.md#browser-assets). The [skin map](src/Shared/Styles/_appearance.scss) supplies the palette buttons and the light and dark accent colors. Sass runs only on the build machine.

To change language support, update [the extension map](src/Modules/Editor/Scripts/languages.js) and [the workspace allowlist](src/Modules/Files/Services/Workspace.php) together. Check any new snippet or worker requirements in [the Vite configuration](vite.config.mjs), the [release asset checks](tools/release.php) and the [asset tests](tests/Feature/ReleaseTest.php).

#### Routes and custom clients

Open the installation folder directly. A single [entry point](public/index.php) dispatches requests through [the dispatcher](src/Core/Routing/dispatch.php). The bundled Apache rewrite rules enable clean paths at the domain root or in a subfolder. If rewriting is unavailable, the application automatically uses query routes. Both forms remain accepted when rewriting is enabled; the former script URLs have been retired.

Page links identify the current destination in the path. For a saved project, prefix workspace pages with `project/<slug>/`, for example `project/shop/files/index.php`. A staging editor uses `project/shop/stage/<id>`. The default workspace omits the project prefix. Search terms, sort order, pagination and optional editor controls stay in the query string.

The Mail and Projects sidebars open one view at a time. You can bookmark each view and use Back and Forward to revisit it. Mail keeps the selected site in `folder` and preserves unsaved fields when you switch sections within that site. Without rewriting, a link such as `mail/test` uses `?route=mail&view=test`.

| Action | Relative URL | Method |
| --- | --- | --- |
| Open the manager | `./` or `project/<slug>` | GET |
| Open a file or review a change | `files/<path>` or `review/<path>` | GET |
| Open a workspace panel | `source`, `bookmarks` or `terminal` | GET |
| Open a settings section at the workspace root | `settings/<section>` | GET |
| Inspect server activity and history | `server/activity` or `server/history` | GET |
| Edit a builder page | `builder/pages/<page>` or `builder/sites/<id>/pages/<page>` | GET |
| Open an account builder project | `builder/account/sites/<id>` | GET |
| Browse a table or its structure | `database/db/<name>/tables/<table>` or `database/db/<name>/tables/<table>/columns` | GET |
| Open a row edit form | `database/db/<name>/tables/<table>/rows/<id>/edit` | GET |
| Open the schema or a query tab | `database/db/<name>/schema` or `database/db/<name>/query/tabs/<number>` | GET |
| Sign in or set up an account | `login` | GET, POST |
| List or read files | `api/files/node/path/to/folder` or `api/files/content/path/to/file` (use `api/files/node` for the root) | GET |
| Change files | `api/files/save_content` and other write operations | POST |
| List or upload files | `api/uploads` | GET, POST |
| Preview or download | `api/download` with the parameters returned by the listing | GET |
| Open the image editor | `image` | GET |
| Start a blank image canvas | `image/new` | GET |
| Open the Mail inbox | `mail` or `mail/conversations` | GET |
| Choose a deployed site or change mail defaults | `mail/settings` | GET |
| Design and preview email templates | `mail/templates` | GET |
| Create a template or use a starter | `mail/templates/new` or `mail/templates/starter-<name>` | GET |
| Edit a saved email template | `mail/templates/edit/<id>` | GET |
| Inspect delivery history for a submission | `mail/history/<submission>` | GET |
| Test delivery or inspect captured messages | `mail/test` or `mail/catcher` | GET |
| List approved projects | `projects` | GET |
| Add or edit a project | `projects/new` or `projects/edit/<slug>` | GET, POST |
| Staging and release history | `projects/releases/<slug>` or `projects/releases` for the default workspace | GET |
| Open a staging workspace | `projects/releases/<slug>/workspace/<id>` or `projects/releases/workspace/<id>` | GET |
| Open the staging assistant | `stage/<id>/assistant` | GET |
| List changes or review a diff | `api/source` with optional `path`, `head` and file `hash` from the change list | GET |
| Browse checkpoint history | `api/source?history=1` with optional `cursor` from the previous page | GET |
| Compare two checkpoints or review a file diff | `api/source?from=ID&to=ID` with optional `path` | GET |
| Inspect a checkpoint or its file diff | `api/source?checkpoint=ID` with optional `path` | GET |
| Restore one file | `api/source` with `action=restore`, `path`, the preview’s `source` as `checkpoint`, and its `expected` workspace hash | POST |
| Save a checkpoint | `api/source` with `head`, `message` and a JSON-encoded `files` list of selected path/hash pairs | POST |
| Search recovery history | `api/activity?section=history` (also `versions` or `trash`) with optional `q`, `page` (zero-based), `from` and `until` (Unix seconds, exclusive end) | GET |
| Search activity logs with SQLite | `api/activity?section=activity` with the same filters | GET |
| Inspect storage | `api/settings?section=storage&database=system` (also `users` or `mail`, with optional workspace-relative `folder` for Mail) | GET |
| Maintain storage | Same endpoint with an `action` of `retention`, `check`, `backup`, `compact` or `cleanup` and a CSRF token | POST |
| Manage activity and recovery | `api/activity` with an `action` and CSRF token | POST |
| Sign out | `logout` | POST |

On hosts without rewriting, use `?route=files&operation=get_node`, `?route=source`, and the equivalent query routes instead. Keep the remaining parameters as query parameters.

Encode each filename segment separately; keep path separators as `/` because many Apache hosts reject encoded slashes. The previous `api/files/get_node?id=…` and `api/files/get_content?id=…` forms remain available.

Application code should generate links with the named `routeUrl()` utility: PHP uses `routeUrl('files', ['operation'=>'get_content', 'id'=>$path])`, while JavaScript uses `routeUrl('files', {operation:'get_content', id:path})` from `src/Shared/Scripts/routes.js`. The PHP route configuration supplies the names and clean paths to both the dispatcher and browser. The utility selects the rewrite-aware or query form and encodes parameters; callers should not concatenate route query strings.

For signed-in POSTs, include the page's `csrf-token` meta value in the `X-CSRF-Token` header or the `csrf` form field. When updating text or images, send `info.revision` from `get_content` as `revision`. Use the new revision returned on success. A missing revision returns HTTP 428 and a stale one returns 409.

### 2. Choose the file workspace

`make dev` opens the local document root in [public/](public/). The breadcrumb shows `/` for the currently managed root. Set `FM_ROOT` to an existing absolute directory to edit a different project or to use the private [storage/files/](storage/files/) folder. Give PHP read and write access. Keep private state separate from the workspace and on the same filesystem. See [deployment setup](DEPLOY.md#where-files-live) for the hosted default and path overrides.

In local development, open **Settings → Workspace** to switch to the site document root, your home folder, or a subfolder under your home folder. The choice is saved in private state and applies immediately. To manage the entire home folder, place your private state outside it on the same filesystem.

To set the initial workspace or change the private state directory, create `storage/dev.json` with absolute paths and restart `make dev`. A workspace already saved through Settings takes precedence over the initial workspace in this file. The environment variables `FM_ROOT` and `FM_STATE` override these settings. Git ignores this local configuration.

```json
{
  "workspace": "/absolute/path/to/folder",
  "state": "/absolute/path/to/private-state"
}
```

```sh
mkdir -p storage/files/scratch
export FM_ROOT="$PWD/storage/files"
```

For a different workspace, create a test folder there instead. Use a dedicated folder with disposable files during development. The application retains deleted items and revisions under `storage/state/` by default. To list recovery records for the default development root, run `FM_ROOT="$PWD/public" php public/index.php`. For deployed installations follow [the recovery instructions](DEPLOY.md#optional-command-line-recovery).

### 3. Optionally configure an environment-managed login

Skip this step to create your account in the browser. To manage sign-in through the server environment instead, set both variables in the terminal that launches PHP.

```sh
export FM_EMAIL='dev@filemagician.com'
export FM_PASSWORD_HASH="$(php -r '
    $password = bin2hex(random_bytes(16));
    fwrite(STDERR, "Local password: " . $password . PHP_EOL);
    echo password_hash($password, PASSWORD_DEFAULT);
')"
```

Save the **local password** printed in the terminal for sign-in. The command exports only its hash and the email. These settings last for the current shell session.

- **Installations that previously used built-in credentials** must set a new password. Previous credentials remain in Git history. Change the old password anywhere else you used it.
- **Configured accounts** require both settings. Supply a valid email and the full output of [`password_hash()`](https://www.php.net/manual/en/function.password-hash.php). Preserve the literal dollar signs in the hash. Set the values in the PHP environment or in the private `filemagician.ini` shown during setup. The PHP environment overrides the INI. The app does not read `.env` files.
- **Troubleshooting** — If either variable is set but the pair is incomplete or invalid, the login page returns HTTP 503 and disables sign-in. Check the environment of the running PHP process and restart it after changes.

No image base URL is needed. The application serves files and thumbnails through [the download route](src/Modules/Files/Controllers/DownloadController.php) after checking the session. `FM_TIMEZONE` defaults to `Asia/Kolkata`.

### 4. Run and verify

From inside the `fileMagician/` checkout, run the following command.

```sh
make dev
```

Open [the local sign-in page](http://127.0.0.1:8000/login) and create an account on the first run or sign in with your existing account. If you configured credentials in step 3, use that email and password. The local server also provides `/forgot-password` and accepts `/logout` as a signed-in form submission. Opening an item adds its workspace-relative path to the address bar, for example `/files/scratch/hello.txt`. Copy the link, reload it, or use browser Back and Forward to revisit opened items. Links require a signed-in session. The [shared-hosting ZIP](DEPLOY.md) uses clean paths on Apache when its included rewrite rules are enabled, and query routes otherwise, including `?open=scratch%2Fhello.txt` for file links.

Unknown local pages show fileMagician’s 404 page. Legacy query routes remain available. Missing assets return a plain 404.

Without Make, run `npm run build && php -S 127.0.0.1:8000 -t public tools/dev-router.php`. For continuous rebuilds in that setup, run `npm run dev` in a second terminal.

1. Open the **…** menu beside **scratch** or right-click the folder, then choose **New file**. On a phone, use **Toggle explorer** first. Name it `hello.txt`.
2. Open the file, type a line, and press **Ctrl+S** or **Cmd+S**. Reopen it to verify the saved text.
3. Select **scratch** and use **Add files** to upload a small test file. To try extraction, select a trusted ZIP in the folder listing and click **Extract**.
4. Sign out and press **Ctrl+C** in the terminal to stop the server.

## Maintenance

See [DEPLOY.md](DEPLOY.md) for hosting requirements, backups, and upgrades.

### Tests

All test suites run from PHP with PHPUnit. Use the build prerequisites above, Composer 2 and PHP cURL, ZIP, Phar and zlib. The Make targets build a fresh ZIP and install the locked test dependencies. The browser targets also install the Playwright browsers and use Node.js to run the driver on the development machine. The deployment ZIP contains none of the test tools.

| Command | Checks |
| --- | --- |
| `make test` | Unit, release, Chromium, Firefox and WebKit suites plus HTTP checks against both source and packaged PHP |
| `make test-php` | Unit, HTTP and release suites without launching browsers |
| `make test-browser` | Chromium, Firefox and WebKit against a subfolder installation |
| `make test-safari` | Opt-in native Safari smoke test on macOS. Requires [Safari WebDriver](https://developer.apple.com/documentation/safari-developer-tools/macos-enabling-webdriver) and closes its isolated test session after the run. |
| `make test-terminal` | Local sign-in routes and real development shell in Chromium using the local PTY dependency and Git |

Tests start temporary loopback servers and use disposable credentials and workspaces. The release suite verifies the single PHP file, separate license, checksum, direct script rejection, root and subfolder installation, private storage, code expiry and simultaneous setup attempts. To rerun checks against the current build, use `vendor/php/bin/phpunit --testsuite app` or `vendor/php/bin/phpunit --testsuite browser --filter firefox`.

### Maintaining the source

Register endpoints in the owning module’s `routes.php`. The [dispatcher](src/Core/Routing/dispatch.php) enforces access and HTTP method checks before invoking a controller. The [HTTP bootstrap](src/Core/Http/bootstrap.php) also supplies helpers to the development server. Extend the route parity test when adding URL formats.

The [inbox dispatcher](src/Modules/Mail/Controllers/InboxController.php) maps supported view names to controller methods. Add an explicit entry when adding a view. The shared route guards handle sign-in, method checks, CSRF and read-only projects.

In development, add starter files to `library/builtin/<category>/`. Page Builder discovers supported files at runtime and caches the catalog for five minutes. The [release builder](tools/starter-media.php) packages supported files under `library/` in the ZIP. New files need no catalog entry. Page Builder derives labels and stable IDs from paths. It recognizes the original filename prefixes in template categories so existing drafts and exported URLs keep working.

Raster thumbnails use WebP when the browser explicitly accepts it and GD can encode it. The PNG fallback and the original files remain available. Thumbnail caches distinguish formats by the Accept header and ETag.

Reviewed SVGs with animation or styling carry a trailing Ed25519 signature over the exact preceding bytes. [MediaFile](src/Modules/MediaLibrary/Services/MediaFile.php) verifies them with PHP Sodium at discovery and delivery. The release builder never signs incoming files. Use PHP Sodium for release builds and preserve the SVG bytes when checking out the repository. New, unsigned SVGs must pass the static SVG validator. To change reviewed artwork, independently review each file that needs the exception, sign the reviewed bytes offline with a fresh key and add the public verification key alongside the signatures. Retain earlier public keys while installed libraries still use them. Keep signing keys out of the repository and release.

Place each application class, interface, trait or enum in its own PSR-4 file under `src/` with a semicolon-style namespace declaration. The [bundler](tools/bundle.php) starts from [the manager](public/index.php) and [the receiver](src/Modules/Forms/Receiver/index.php) separately. It [resolves static references](tools/bundle-classes.php) through Composer and includes only reachable application and PHPMailer classes, with parents, interfaces and traits first. For dynamic dispatch, reference the class explicitly with `Example::class` so discovery can find it. An unused import or a string containing a class name is insufficient. Run `make test` after changing routes or module boundaries.

Use `git rev-parse HEAD`, `git blame README.md` and `git show HEAD` for local history and change reports.

### Updating dependencies

```sh
composer outdated --direct
composer audit --locked
npm outdated
npm audit
```

Review version constraints and release notes before upgrading. Check the full dependency tree with `npm ls --all`. Update the manifests and lock files together, rebuild with `npm run build`, and run the tests above.

## TODO

### Safety and reliability

- [x] Replace built-in credentials and invalidate sessions after credential changes.
- [x] Update dependencies and replace the committed vendor tree with lock files.
- [x] Build assets with Vite and use a TypeScript explorer, right-side panels and inline confirmations.
- [x] Exercise keyboard file actions, drag-and-drop and phone-width navigation in Chromium.
- [x] Choose the site's document root or a site subfolder during setup and switch workspaces in Settings.
- [x] Require authenticated POST requests and CSRF checks for file changes.
- [x] Reject duplicate creation and move collisions, and support empty saves.
- [x] Add archive expansion limits and regression tests for extraction conflicts.
- [x] Test file management, editor saves, uploads and image edits in Chromium.
- [x] Keep pending editor changes when renaming an open file.
- [x] Add login throttling, idle and absolute session expiry, and HTTPS enforcement.
- [x] Preserve overwritten files and trash with collision-safe command-line recovery.
- [x] Check concurrent saves, quota rejection and interrupted archive recovery.
- [x] Run Chromium, Firefox and WebKit regression tests plus a native Safari smoke test.
- [x] Bundle the application into one compact PHP file with separate static assets and license notices.
- [x] Minify CSS and JavaScript, organize assets by type and load selected Ace modes on demand.
- [x] Document source responsibilities and compare source and release behavior in the test suite.
- [x] Remove unused developer packages and keep PHP package dependencies confined to testing.
- [x] Add one-time account creation for shared hosting with no terminal access.
- [x] Group handlers, views and browser modules by responsibility under `src/`.
- [x] Route all application requests through one entry point and remove script names and PHP version headers from application responses.
- [x] Run unit, HTTP, release and browser regression tests through PHPUnit.
- [x] Add account management and recovery history controls in the signed-in interface.
- [x] Show storage usage and retention controls.
- [ ] Automate release checks on PHP 8.4 and 8.5 and broaden native Safari coverage.

### Editing and file management

- [x] Add side-by-side Markdown preview and CSV grid editing.
- [x] Preview Office documents locally and edit copies while preserving originals.
- [x] Add a workspace prompt and links to separately authenticated database and terminal tools.
- [x] Embed an approved browser terminal in an optional System tab, disabled by default.
- [x] Start a local interactive System terminal from `make dev`.
- [x] Resize and optimize image copies with a size comparison.
- [x] Add layered Fabric.js editing, reusable projects, brushes, overlays and SVG tools.
- [x] Render workspace output with xterm.js and report empty results and missing paths.
- [x] Support inline terminal input, independent tabs, resizable splits, keyboard shortcuts and fullscreen.
- [x] Use modular SCSS, shared appearance controls, icon toolbars and a collapsible desktop explorer.
- [ ] Preserve document styling, spreadsheet formulas and cell types in Office edits.
- [ ] Add a visual HTML editor.
- [ ] Show an outline of functions and variables in the active file.
- [x] Allow users to change permissions on a single file or folder.
- [x] Create ZIP archives from selected files or folders.
- [ ] Create TAR archives from selected items.

## Contributing

Pick a TODO item or [open an issue](https://github.com/RN-Kushwaha/fileMagician/issues) to discuss a change. In your pull request, describe the behavior you changed, list the checks you ran, and include screenshots for interface changes. Update **Features** and **TODO** when a change ships.

## Support

The footer displays the release version when a build is made from a clean Git checkout at an exact version tag, such as `v1.2.3`. Untagged or modified checkouts, source archives without Git metadata, and builds without Git display `Dev` and a content-derived build ID. An unpackaged checkout displays `Dev source`. The optional `FM_VERSION` environment variable supplies a version at build time. The [release builder](tools/release.php) validates the version and writes the `FM_VERSION` PHP constant into `index.php`. Changing the server environment later leaves that embedded value unchanged. The footer marks a manual version as `Unverified` unless it matches the clean checkout’s exact release tag. Hover over the version to see the build ID and verification status.

Select the arrow beside the version and choose **Check for updates**. The panel shows **Checking…** while the request runs and **✓ Checked** when it succeeds. **Cached** means the server reused a result from the last two minutes. If the check fails, you can retry or browse releases on GitHub.

An amber dot marks a newer release for a tagged build, including beta patches. On supported installations, choose **Install update**. Your server downloads the ZIP and signature, verifies the package, extracts the application files into private storage, backs up the current application and activates the new version. Save your work before selecting **Reload**. Automatic checks never install software. Older builds need one manual upgrade to a trusted package containing the verification key.

The panel offers upgrade actions only for a confirmed newer release. On the local development server, a release tag already in the checkout’s Git history shows **Already includes**. If a development or unverified build cannot be compared, the panel shows release notes without suggesting an upgrade. For a confirmed update that needs manual installation, **Save ZIP to device** downloads a copy and leaves the server unchanged.

Daily checks are on by default. When you open the workspace, the server checks GitHub if at least 24 hours have passed since the last attempt. To turn off automatic checks in this browser, clear **Settings → Updates → Check for updates daily**. You can still check manually from the footer. See [Backup and upgrade](DEPLOY.md#backup-and-upgrade) before installing a release.

You can also open **Server information** and choose **Copy for bug report** to copy the application version, build ID and verification status. The copy action does not include server configuration or file paths.

For help or bug reports, [search existing issues](https://github.com/RN-Kushwaha/fileMagician/issues) or [open a new issue](https://github.com/RN-Kushwaha/fileMagician/issues/new). Include the application version or build identifier from the footer, PHP version, browser, steps to reproduce, and expected and actual results. Remove credentials, private paths, and file contents from logs and screenshots.

### Buy me a coffee

If fileMagician saves you time, you can support development and maintenance with a coffee.

<a href="https://www.buymeacoffee.com/RNkushwaha"><img align="left" src="https://cdn.buymeacoffee.com/buttons/v2/default-yellow.png" height="50" width="210" alt="RNkushwaha" /></a>
<br clear="left" />

## Credits

Created by [RN Kushwaha](https://github.com/RN-Kushwaha).

- **Editing** — [Ace](https://ace.c9.io/) and [Fabric.js](https://fabricjs.com/)
- **Terminal** — [xterm.js](https://xtermjs.org/) and its Fit addon
- **Build tools** — [Vite](https://vite.dev/), [Sass](https://sass-lang.com/) and [TypeScript](https://www.typescriptlang.org/)
- **Icons** — [Lucide](https://lucide.dev/)
- **Document tools** — [Marked](https://marked.js.org/), [Papa Parse](https://www.papaparse.com/), [SheetJS](https://www.npmjs.com/package/@e965/xlsx) and the [Word binary text specification](https://learn.microsoft.com/en-us/openspecs/office_file_formats/ms-doc/01d5d8c4-cf9c-4ef9-80fd-439e763cfe01)
- **Testing** — [PHPUnit](https://phpunit.de/) and [Playwright for PHP](https://packagist.org/packages/playwright-php/playwright)

## License

fileMagician is released under the [MIT License](LICENSE.txt). Bundled third-party projects retain their own licenses.
