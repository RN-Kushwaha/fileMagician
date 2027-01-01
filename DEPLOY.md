# Install fileMagician on shared hosting

You need an HTTPS site, PHP 8.4.1 or newer in the 8.x series, and a hosting file manager that can open the folder above the website directory. The ZIP includes the built assets. The standard setup needs no terminal, database, separate installer, or environment file. To give the editor its own hostname while managing your main site, follow [the subdomain setup](#install-on-a-separate-subdomain).

## Configuration names

Use the `FM_` prefix for fileMagician environment variables and private INI keys. If you have an earlier configuration, rename the keys in both places before starting the updated manager. Keep the values unchanged. The PHP environment takes precedence over the INI. Unknown INI keys prevent startup, and unrecognized environment variables have no effect. The `FM_VERSION` environment variable applies only when building the ZIP.

The [configuration reader](src/Core/Configuration/Config.php) accepts these keys in the private `filemagician.ini` and the PHP environment.

| Purpose | Keys |
|---|---|
| Workspace and storage | `FM_ROOT`, `FM_STATE`, `FM_PROJECTS`, `FM_SAVE_MODE`, `FM_QUOTA_BYTES` |
| Account and time zone | `FM_EMAIL`, `FM_PASSWORD_HASH`, `FM_TIMEZONE` |
| Data and media | `FM_DATABASES`, `FM_SQLITE`, `FM_METADATA_INDEX`, `FM_LIBRARY`, `FM_FORM_ROOT` |
| Releases | `FM_RELEASE_LINK`, `FM_RELEASE_KEEP`, `FM_RELEASE_EXCLUDES` |
| External terminal | `FM_TERMINAL_URL` |

Set `FM_MAIL_MODE=capture` in the PHP environment of the process handling mail if you want to capture messages during testing. Keep build, development and mail environment variables out of the private INI.

## First launch

1. In your hosting panel, select the PHP version and enable HTTPS. Create an empty subfolder such as `public_html/filemagician/` within the site you want to manage.
2. Upload **fileMagician.zip** there, extract it and remove the uploaded ZIP. Check that `index.php`, `.htaccess`, `favicon.ico`, `assets/`, `library/`, `LICENSE.txt` and `THIRD-PARTY-LICENSES.txt` are together. Keep the subfolders and `library/.htaccess` intact. If your panel adds a containing folder, use its URL.
3. Open the folder in your browser, for example `https://example.com/filemagician/`. The sign-in page will show **Create your account** and the location of a private setup code.
4. In the hosting file manager go up one level from `public_html`. Open the folder named on the page, then its `state` directory. Open the randomly named file beginning with `setup-code-` and copy the code into the form. Keep **Site document root** or choose **Site subfolder**, click **Browse folders**, and select **Use this folder** once you reach the right directory. Enter your email and a unique password twice, then select **Create account**. Save the eight one-time backup codes shown on the next screen before continuing.
5. Sign in. The Explorer lists your site's existing files. Create and download a small test file to verify that PHP can write to the site, then remove it.

The code proves access to the hosting account. It expires after 30 minutes. Reload the sign-in page to generate a fresh code after expiry. Creating the account removes the code and disables setup. The app stores the email, password hash and backup code hashes in `state/users.sqlite` or private `state/account.json`. Keep both the codes and the entire state directory private. [Choose storage before setup](#optional-activity-storage).

## Install on a separate subdomain

This example serves fileMagician at `https://editor.example.com` and lets it edit the live files for `https://example.com`. The editor gets its own browser origin. Its PHP process still needs filesystem access to the main site's directory.

1. **Find the main site's document root.** In your hosting panel, open the domain settings for `example.com` and copy the full filesystem path. Your main site might use `/home/account/public_html`. Back up the site before editing live files.
2. **Create the editor subdomain.** Add `editor.example.com` with its own document root, such as `/home/account/editor.example.com`. Choose a directory outside the main site's document root so the main site does not also serve the editor from a subfolder. Enable HTTPS, redirect HTTP to HTTPS, and select PHP 8.4.1 or newer in the 8.x series.
3. **Create a private state directory.** In the hosting file manager, create `/home/account/filemagician-private/state`. Keep it outside both document roots and on the same filesystem as the managed site. The editor's PHP process needs write access. Keep this folder private to the hosting account and its PHP process.
4. **Extract the release in the editor document root.** Upload `fileMagician.zip` to `/home/account/editor.example.com`, extract it, and remove the uploaded ZIP. Confirm that `index.php`, `.htaccess`, `assets/` and `library/` are directly inside that document root.
5. **Set the workspace and state paths.** Open the editor's setup page and create `filemagician.ini` at the exact private path it shows. Use the hosting file manager and substitute the absolute paths from your hosting account. You can also supply these values through your host's PHP environment settings.

   ```text
   FM_ROOT=/home/account/public_html
   FM_STATE=/home/account/filemagician-private/state
   ```

   The second value points to the state directory itself, including `/state` in this example. Reload the setup page after saving the INI. The PHP environment overrides individual INI settings. A shell export only affects processes launched from that shell, and fileMagician does not load `.env`. [PHP-FPM configuration](https://www.php.net/manual/en/install.fpm.configuration.php#clear-env)

6. **Create your account.** Open `https://editor.example.com`. In the hosting file manager, open the file beginning with `setup-code-` in `/home/account/filemagician-private/state/` and enter its one-time code along with your email and password, then choose **Create account**. Save the eight one-time backup codes shown after setup. Setting `FM_ROOT` fixes the workspace in your host's configuration, so the browser's workspace picker is unavailable.
7. **Verify the workspace before editing.** Sign in and open **Server → Server information**. Confirm that **Workspace** shows the main site's document root. In Explorer, create a temporary text file, save a short line, and reopen it. Confirm in the hosting file manager that the file lives under the main site's directory, then remove it.

### If the host blocks cross-directory access

- If **Workspace** points to the editor's directory, check `FM_ROOT` in the private INI and any override in the PHP environment. If the setup code appears in the default state folder, check `FM_STATE` before creating the account.
- If you see **Sign-in is disabled**, files are missing, or saves fail, check the editor site's PHP error log. Ask support to confirm the editor's PHP process has read access to its own installation and read and write access to the main site's document root and private state directory. Ask about `open_basedir` or account isolation if permissions look correct. Request access only to the specific directories this setup needs. [PHP filesystem restrictions](https://www.php.net/manual/en/ini.core.php#ini.open-basedir)
- If your host cannot grant access across those directories, the [standard subfolder setup](#first-launch) can manage the main site on that host. A separate editor origin requires a hosting plan that supports this layout.

If you already use fileMagician in a subfolder, back up its private state before moving. Set `FM_STATE` to the existing private state directory to retain your account and history. If you move the state directory too, use its new absolute path. Sign in again on the new hostname. Once the new install is verified, disable access to the old one.

## Optional system terminal

The shared-hosting release keeps **System** disabled by default. To enable it there, use an existing web terminal with its own authentication and access controls.

1. Choose a trusted provider that explicitly permits embedding by your fileMagician site. Use a separate hostname and a restricted account. Configure the provider's working directory and tools independently. To edit the same files, it must have access to the same workspace. Keep the private state folder and application credentials out of that account's reach.
2. Set `FM_TERMINAL_URL` in the PHP host environment, for example `https://terminal.example.com/session/`. Use a lowercase hostname, optional port and simple path. Omit credentials, session IDs, query strings and fragments. Apply the setting and reload fileMagician. Remove the variable to disable the panel for subsequent page loads.
3. Select **Terminal → System**. The provider loads only when selected. Sign in and check the current directory with `pwd`. Changes made by the provider bypass fileMagician's history, locks and quota checks. Save pending edits first and refresh the explorer after external changes.
4. Sign out of the provider separately. Closing the panel or signing out of fileMagician does not guarantee that remote processes or the provider session end.

The source checkout has a built-in local shell under `make dev`. See [the local setup](README.md#system-terminal). To use an external provider in development, start with `FM_DEV_TERMINAL=0` and set `FM_TERMINAL_URL`. Local HTTP providers require distinct `localhost` and `127.0.0.1` hostnames.

If the provider blocks embedding, needs a different sign-in origin or requires cookies the browser blocks inside a frame, use **Open separately**. Keep the provider's protections in place.

## Recover a password

Choose **Forgot password?** and enter an unused backup code from registration, or open the randomly named file beginning with `recovery-code-` in the private state folder shown on the page and copy its first line. Enter a new password. The hosting-file code expires after 30 minutes. Backup codes are shown once when generated. Only their digests are stored. Either type is consumed by a successful reset. Existing sessions expire when the credentials change. If the account is configured in the environment, use the hosting settings to replace the password hash.

After signing in to an account created through browser setup, open **Profile → Backup codes** to see how many codes remain, generate a set for an existing account, or replace lost codes. This requires a recent sign-in. Replacing a set invalidates every previous code. Copy the new codes from the one-time display and store them offline or in a password manager. For a sign-in configured through the server environment, this menu item shows how to recover access through server configuration.

## Where files live

For an installation under `public_html`, the default layout looks like this. The suffix is specific to the installation path.

```text
account home/
├── public_html/                  managed website files
│   └── filemagician/             extracted application
└── filemagician-<suffix>/state/  private account, locks, login limits and recovery history
```

Fresh installs manage the document root of the site that serves the app. An addon domain uses its own document root. The app folder is excluded from workspace operations. If you install directly at a document root, the release's entry point and bundled files are excluded. Uploads and saves update live files, and your site's normal web-server rules apply to them. Keep independent backups.

The browser text editor and Explorer uploads stage changes for **Review & Publish** on hosting. Local saves and uploads take effect immediately on the loopback PHP development server. Set `FM_SAVE_MODE=review` to try the hosted workflow locally.

Use **Publish queue** in the Explorer to review and publish up to 20 staged files together. The queue and the last ten published batches live in the workspace's private recovery storage. Rollback restores overwritten files and removes new files from that batch. If a file was edited after publication, rollback stops before changing any files. The workflow uses PHP filesystem operations and needs no Git, shell access, or SQLite. Existing file operations outside text saves and Explorer uploads use their separate flows.

Existing installs retain their current folder until you use **Settings → Workspace**. Select **Site document root** or use **Browse folders** to select an existing, PHP-writable subfolder, then choose **Save and switch**. The app saves the choice in private state and opens the selected workspace. Files and recovery history stay where they are. Reload other open fileMagician tabs before making changes.

`workspace.txt` was the older hosting-panel configuration method. The app reads existing copies until a workspace is saved through Settings. An explicit `FM_ROOT` in the PHP environment takes precedence and makes the Settings control read-only. Use that environment option to manage a directory outside the site. Keep state outside the managed folder and all web roots, on the same filesystem as the managed directory. Do not expose private state through a web-server alias or another hosted domain.

## Work with saved projects

The default workspace, file editor, image editor, and database tools are available without a saved project. Open **Projects** from the titlebar when you want separate workspace tabs. Select **New project**, enter a name, choose **Browse folders**, then select **Use this folder** and **Add project**. You can also type a path relative to the approval directory shown on the page. On shared hosting, that directory is the site's document root, or the directory configured with `FM_ROOT`.

Select a project name to open its workspace in a new tab. Folder paths starting with `./` are relative to the approval directory. Use **Copy full path** to copy the absolute location. The row icons open staging, releases and the database. Use **Explorer** in the title bar to return to the current workspace. Project URLs use a readable slug such as `project/test-repo` or `?project=test-repo` on hosts without rewriting. If a slug is taken, a number is added. Existing project links still work. Removing a project closes its links and leaves the files in place. Files reachable in the default workspace remain available there.

Choose **Edit** beside a saved project to change its name, folder or mode. Select **Save changes** below the project settings to apply your edits, or **Cancel** to return to the list without saving. Renaming keeps the project link and open editor tabs working. A folder change keeps the project link and blocks saves from old tabs. Save your work before changing the folder, then reopen the project from the picker.

Click the project name or folder path in Explorer to edit the project, open another approved workspace in a new tab, or manage projects. Server-managed projects can be edited through the server configuration.

Open **Notes** from the title bar to browse saved notes. Project tabs open the project notebook. Choose **Account notes** to see notes shared across your project tabs and the Projects page. Each existing notebook appears as one note until you add more.

Search titles, content, categories and tags in the Notes title bar. Use the folder and tag icons to filter results and the sort icon to order them by last update or title. Both the list and the reading view follow your date and time settings. Select a category or tag in the reading view to filter the list. Select a note to read it. On narrow screens, **All notes** returns to the list.

Hover over a note or focus it with the keyboard to reveal **Pin**, **Edit** and **Delete**. Touchscreens show these actions directly. You can also use them in the reading view. Pinned notes stay at the top of their notebook, including in search results. The selected sort order applies within each group. Pinning leaves the last edit time unchanged. Deleting a note requires confirmation.

Select **+** (New note) to start a separate note. Titles are optional. Type a category or choose one from the notebook. Add up to 50 tags using Enter or commas. Select the × on a tag to remove it. The icon toolbar supports headings, lists, links, tables, columns, and uploaded or pasted images. Hover over an icon for its name. **Video** accepts direct HTTPS MP4, WebM, and Ogg URLs and opens YouTube or Vimeo previews when you click their cards.

Edits autosave to private storage outside the web root and project files. Select the checkmark (Done) to return to reading. Each notebook can store up to 2 MiB across all notes, including formatting and embedded images. **Download HTML** and **Download JSON** export the current note, including its category, tags and unsaved edits. Choose **New note** and **Import JSON** to restore a fileMagician export, including older plain-text exports. If another tab saves first, you can download your draft or load the saved copy.

Open **Page builder** from the bottom bar. **Project draft** keeps a site draft with named pages for the current project. **Account sandbox** keeps a separate private site draft. Use **Add page** to start blank or pick a page template and site type. Drag **Blocks** or **Presets** onto the preview, or reorder them in the outline. Use **Site theme** for shared styling and a block’s **Gradients** settings for individual overrides. Preview in **Desktop** or **Mobile**, then choose **Save draft** to store the site privately.

In **New project**, choose a starter, theme, and site width, then preview the selected pages on desktop or mobile. The **Service business** starter includes Home, Services, About, and an inquiry page. Configure the inquiry form’s submission URL before publishing. Use the eye icon on a component card to preview it before adding it. **Site theme → Typography** lets you change heading and body fonts after setup.

New builder projects use a shared **Site layout** for the header and footer. Edit the layout once to update every page that uses it. The header includes the logo, navigation, and top ribbon. In **Add page**, select a layout and a content template. In **Site layouts**, use **Override header on this page** or **Override footer on this page** to make a local copy, and **Use shared** to restore inheritance. For an existing site, create a layout from the current page, then assign it individually or use **Apply to standalone pages** for a batch of visual pages.

Select a header block and open **Navigation menu → Menu settings → Menu search** to add a search icon or a visible search bar. Search matches page titles and headings in the exported site. On small screens, visitors open the hamburger menu to reach navigation links and search.

Find 20 paired main menu and top ribbon presets under **Presets → Menus**. Click **Edit brand logo** in the header preview to upload a logo, enter a linked image path or HTTPS URL, or choose a sample. Set the logo height and choose whether to show the brand name beside it. The draft stores uploaded logos and the ZIP includes their image files.

Open **Edit HTML** to work on source beside the preview. Drag either divider, or focus it and use the arrow keys, to resize the editor or file explorer. The file explorer supports nested folders and path search. **Wrap source lines** toggles line wrapping.

Find hero and banner photos, editorial images, profile photos, and sample logos in **Images**. In **Components**, choose **Banner sliders** or **Images and video** for ready-made layouts. The **Video card** includes a short sample reel you can replace with your own file path or HTTPS video URL.

Add **YouTube video**, **Instagram post or Reel**, or **X post** from **Components → Images and video**, then paste a public URL in **Block properties**. Visitors can load the embed on demand or open the original link. Use **Preview page in new tab** to try the playback and embed controls.

In the same header inspector, **Navigation menu → Top ribbon** offers ten styles and fields for an announcement, email, phone, and extra links. Use **Hide ribbon after scrolling** to collapse the ribbon. **Site theme → Site width** switches between the 1060 px content width and full width. Enable **Let visitors switch color mode** for a sun or moon button, or choose **Light, dark, and system menu** to include the visitor's device preference.

Under **SEO and publishing**, **Lazy-load images, videos, and embeds** controls generated media. The browser defers images and frames, and the exported script loads video metadata as players approach the viewport. In **Icons**, choose a target, then set **Icon position** and **Icon hover effect**. To place an icon inside a label, drop it onto the desired character or set **After character** explicitly.

**Download JSON** exports the current page and its theme. **Download site JSON** in Page settings exports all pages and the shared theme. **Import JSON** accepts both formats. **Export site ZIP** packages the pages, linked `css/site.css` and `js/site.js`, and bundled images and videos. Remote media keeps its original URL. Contact and newsletter forms use the submission URL configured on each block. To publish, review the export and upload its contents through the project's normal file workflow, keeping the folder structure.

Choose **Local** for immediate text saves and uploads, **Live** to stage those changes in the Publish queue, or **Read-only** to allow browsing and downloads while blocking project writes. Changing a mode invalidates old write tokens. A writable saved project cannot overlap a read-only saved project. If the default workspace overlaps a Live or Read-only project, it follows the strongest overlapping write policy.

Use one trusted operator per installation on shared hosting. Project modes govern fileMagician actions, and Review & Publish lets the operator review changes before they go live. Published PHP runs with the host's PHP account permissions. The hosting provider controls runtime isolation between sites.

To approve projects in separate site directories outside the approval directory, set `FM_PROJECTS` in the editor's PHP environment. Each name maps to an absolute path or an object with `root` and `mode`. Existing path-only entries keep the environment's default. The host must give the editor's PHP process access to each directory. All approved directories must be on the same filesystem as the private state directory. When this variable is set, workspace tools require one of the projects approved by the host.

```text
FM_PROJECTS={"Main site":{"root":"/home/account/public_html","mode":"live"},"Store":{"root":"/home/account/store.example.com","mode":"readonly"}}
```

The installed CLI recovery command uses explicit PHP environment settings because it has no web document root.

## Staging and releases

### Create a workspace

1. Open **Projects → Staging & releases** for a writable project, or open the project menu in Explorer. Check the project name in the sidebar and the live folder before continuing. Existing `/releases` bookmarks redirect to the corresponding Projects page on hosts with clean URLs.
2. Choose **Create staging workspace**. Review the proposed private destination, snapshot fingerprint, file count, estimated space and exclusions. Enter a name and choose **Create copy**. A plan is valid once, for 15 minutes, in the session and project that requested it. Review a new plan after a change or failed copy.
3. **Open editor** opens a separate tab with a staging banner. Saves apply immediately to that copy. Use Source control for checkpoints and **Server → Trash** for deleted staging items. Checkpoints work without Git and recovery works without SQLite.
4. Use **Compare changes** to inspect the original, live and staging versions. The comparison covers files, including additions and deletions. It ignores permission-only changes. Text previews are limited to 512 KiB per version. Keep secrets out of project files even when previews are filtered.

PHP needs permission to create private folders beside the state directory, outside the web root, on the same filesystem. The generated staging folder starts with `.filemagician-stage-`. Only its contents are the editable copy. Private metadata, base file contents and backups live under `releases-*` in the state directory. Keep that state private. Back up both locations before moving an installation. Replacing a live root or changing project identity may make the previous history inaccessible.

The default limit is five workspaces per project. The scan accepts up to 10,000 entries, 32 path components, 2,048 bytes per path, 2 MiB of combined path names and 128 MiB per file. It rejects links, other filesystems and special files. Hidden paths, recognized configuration, keys, databases, archives, dependencies, caches and common persistent folders such as uploads and storage are excluded. Add site-specific exclusions as comma-separated paths relative to the live root in the private INI file or PHP environment. Keep these rules stable. Create a new workspace after changing exclusions. A newly excluded path also blocks rollback until the original rules are restored.

```ini
FM_RELEASE_EXCLUDES=public/media,var/runtime,private/customer-data
FM_RELEASE_KEEP=5
```

Review the exclusions for each site. Name-based detection cannot identify every credential or writable directory. Staging-specific settings such as a separate `.env` can be created in the staging copy and stay excluded. Install required dependencies separately. Check available hosting quota as well as filesystem space. The estimate includes a working copy and a private base. The configured `FM_QUOTA_BYTES` also bounds per-project staging and backup storage. History, filesystem overhead and concurrent writes can need extra space. Large operations run within a PHP request. Remove incomplete copies and retry with narrower scope after a timeout.

### AI-assisted staging

Open **Staging & releases → AI assistant** for a ready workspace. Each project can save one provider, model ID and API key for its staging copies. Use the model ID from your account, including the provider prefix for OpenRouter when required. The server needs PHP sodium for key storage and cURL with a trusted certificate store for requests. Allow outbound HTTPS to the chosen provider only.

| Provider | Request endpoint | Authentication |
| --- | --- | --- |
| [OpenAI](https://developers.openai.com/api/docs/quickstart) | api.openai.com/v1/responses | Bearer token |
| [OpenRouter](https://openrouter.ai/docs/api/reference/overview) | openrouter.ai/api/v1/chat/completions | Bearer token |
| [Gemini](https://ai.google.dev/api/generate-content) | generativelanguage.googleapis.com/v1beta/models/{model}:generateContent | x-goog-api-key header |

The installation stores the encrypted profile and its encryption key in separate permission-restricted files inside the project's private release directory. A host administrator or anyone who can read both files can recover credentials. Protect backups accordingly. Save a replacement key to rotate it, then revoke the old key with the provider. **Remove key** deletes both the saved profile and its local encryption key for all staging copies in that project. Existing requests in flight may still complete. Removing a staging copy alone keeps the project connection.

1. Save any pending editor changes. Select **Explain only** or **Propose edits**. Choose up to eight text files of 256 KiB each. Narrow the line ranges to 48 KiB total. Set reference files to **Read only**. A new file target requires an unused name in an existing staging folder.
2. Choose **Preview request**. Read the instructions, paths, excerpts and prompt. The filter rejects release-protected paths, common credential patterns, binary data and hidden direction controls. It cannot identify all personal information or secrets. Remove anything you cannot share. Each preview can authorize one send within ten minutes. Only **Send** contacts the provider. Preview again after a failed attempt. Check its retention and pricing terms. OpenRouter may forward requests to another provider.
3. The assistant reports token counts when supplied. Each project allows six sends per minute. Before sending, the server checks the project storage limit for the request and an additional 320 KiB for the response and audit metadata. A request times out after 40 seconds and has a maximum output budget of 8,192 tokens. Unsupported models, truncated output and invalid proposals can fail. A failed request may still be billable.
4. Review the explanation, both sides of each change and the highlighted diff. Check only the edits you want. Applying creates a staging checkpoint and closes the proposal. A changed source, including a reference file, requires a fresh proposal. The diff reflects the line endings that will be applied to Windows text files. Sign in to the same stage to reopen the latest 20 requests. They include the request, selected excerpts, proposed edits, approvals and checkpoint IDs. Proposals expire for editing after 24 hours. Removing a stage clears its history.
5. Inspect the staging editor and checkpoints before previewing or executing generated code. If a request is interrupted during application, reopen the workspace and inspect the files and checkpoints before requesting another change. Use **Compare & release** for a separate review. The assistant cannot publish, run commands, fetch arbitrary URLs or access the Database workspace.

### Local test and build tasks

Only the loopback development server started by `make dev` offers local tasks. Define a `tasks` object in the private `storage/dev.json` and restart the server. Key it by the canonical **live** project path. Each task is a fixed argument array starting with an absolute executable path. For example, adjust these paths for your installation.

```json
{
  "tasks": {
    "/home/user/site": {
      "Check PHP syntax": ["/usr/bin/php", "-l", "index.php"],
      "Run tests": ["/usr/bin/npm", "test"]
    }
  }
}
```

Open the assistant in a staging copy, review the command under **Local checks**, and confirm each run. No provider connection is required. Only run reviewed project code with trusted dependencies. Tasks hold the workspace lock while running, so other file operations can wait for the task to finish. Tasks start in staging with a minimal environment and display the exit code and up to 64 KiB of combined output. The runner stops the direct process after 30 seconds or excessive output. It is not a sandbox. It cannot contain child processes, network calls or filesystem writes made by the task. Use short foreground checks and a restricted local account. Never put secrets in task arguments. Hosted ZIPs do not enable task execution.

### Database isolation checks

Use **Check database isolation** on a staging copy before enabling a preview. The same advisory appears during comparison. The check compares literal database hosts and names in common root environment files, database URLs and WordPress definitions. It reads regular files up to 64 KiB without evaluating PHP, exposing values or connecting to either database. It treats matching hosts and database names conservatively, including local aliases and different ports. Matching targets block preview marker checks and local tasks. A manually served URL remains accessible according to its host configuration.

An inconclusive or different result cannot establish isolation. Verify actual runtime variables, DNS aliases, grants, storage, queues and external-service credentials separately. Use a separate test database account with no live access. Database backup, sanitization, migration and restoration remain separate work described in the [recovery design](ROADMAP.md#database-staging-and-recovery-design).

### Check a protected preview

Use **Preview setup** to find the exact staging folder. Configure a separate host, its document root, HTTPS and server-side access control through your hosting provider. Map only the selected staging folder. Never serve its parent, the state directory or the file manager itself as the preview. Run it under an appropriately isolated account. The default private permissions require a compatible host setup. Confirm access is denied from a signed-out browser before sharing the URL.

For trusted local PHP projects, a separate loopback server can serve the copy with `php -S 127.0.0.1:8090 -t /absolute/staging/path`. Review the code before running it. Set a test database and independent storage, disable live email, payments and scheduled jobs, and replace production API credentials first. These effects cannot be isolated by copying files.

Enter the protected HTTPS URL or loopback URL. Choose **Check URL**, open the marker in a browser and enter its code within ten minutes. The marker is excluded from publishing. The code must match both the original challenge and the current marker. A replaced marker is left alone. This manual check confirms access to the marker at the time of the check. The manager cannot provision DNS or TLS, verify all access rules, or test the application automatically. It makes no outbound request to the configured host.

### Publish and recover

Finish any queued live edits first. Review changes again immediately before confirming. Live-only edits stay intact. When both versions diverge, resolve the differences in the editor or explicitly keep all conflicting live versions and publish the remaining changes. For a fresh base after a release or external update, create another copy from live. The original snapshot stays fixed for each workspace.

**Publish changed files** backs up affected live files, records the intended changes and applies them individually. Adding and deleting files require same-filesystem hard-link support so recovery can recreate a file without replacing a later addition. Visitors can see mixed versions. Use your site's maintenance mode when needed. Coordinate external writers such as FTP clients, deploy scripts and background jobs. The manager locks its own requests, checks hashes before replacing files and checks copies again, but cannot lock independent writers or provide a transactional filesystem snapshot.

**Release history → Roll back** restores backed-up contents and file permissions, recreates deleted files and removes files added by the release. Empty folders may remain. A release deletion uses its release backup, separate from Trash. No database, persistent upload, message, payment or external action is reversed. Finish queued edits first. Roll back retained releases newest first, on the original active directory. Later edits to affected files block rollback. Save independent changes elsewhere and reconcile them before retrying. **Recover** cancels interrupted preparation or uses the journal to reverse replacements that reached disk. The file journal advances before each replacement. Recovery checks the attempted files and leaves the rest alone. If a path is neither the recorded before nor after version, inspect it manually first.

When SQLite is enabled, workspace removal also clears its history index, bookmarks and recent files. Activity logs follow their own retention period.

The newest five completed releases retain rollback data by default. Configure 1–30 with `FM_RELEASE_KEEP`. The manager keeps up to 100 recent journal summaries after pruning. Removing a workspace permanently deletes its copy, base, file history, checkpoints and Trash. Release backups remain subject to their own retention policy. Remove any host mapping before removing its staging folder.

### Optional static directory switching

Use this only for a standalone static site with a separately hosted manager. Provision a dedicated parent outside the manager web root. Create a `versions` directory with an initial static site such as `versions/initial`, and a sibling symbolic link named `current` pointing at it. Use absolute canonical paths. Configure the public server to follow `current` on each request, deny script execution and serve no sibling directories. Verify the host follows link replacements and plan for cache invalidation and in-flight requests. Keep all writable or persistent data outside the version tree. Then opt in using both settings.

```ini
FM_ROOT=/home/account/static-site/current
FM_RELEASE_LINK=/home/account/static-site/current
```

The default workspace checks the link layout and probes symbolic link replacement before offering **Switch static directory**. Named projects use file publishing. The current and proposed static sites must both contain only supported static file types, with no excluded live paths. Removing a script in staging still requires file publishing. The manager creates a new version from live plus the reviewed changes, preserves existing file and directory permission bits and empty live folders, checks both trees and replaces the link. Verify ownership and ACLs separately. Existing tabs must reload after switching. Rollback checks both directories before restoring the previous link. Neither zero downtime nor cache refresh is guaranteed. Version directories are host-managed and are never automatically deleted after activation. Archive or remove inactive directories only after verifying they are outside your rollback window. Keep a separate backup of the original site.

## Page Builder media folders

Open **Page Builder → Media**. The manager scans each visible collection on first use and caches its catalog in private state for five minutes. **Refresh library** immediately rescans those collections, including changes made by FTP or a hosting panel. Explorer clears the affected cache as soon as a change reaches disk. Staged uploads appear after publishing. Reload an open builder tab to see those changes. Search by filename or folder, filter images and videos, and use **Show more media** to browse larger collections.

| Collection | Where to put files |
| --- | --- |
| Installation | The ZIP provides `library/` beside `index.php`. Add files or subfolders there using FTP or your hosting panel. All projects can use them. |
| Project | Create `library/` inside the selected project or your single workspace. Use Explorer, FTP or your hosting panel. Publish staged uploads before refreshing. |
| Shared | Create `library/` inside the private state directory, or point `FM_LIBRARY` at a dedicated absolute directory outside all web roots. Every approved project can use this collection. |
| Image Editor | Reusable icons and saved presets from this browser are also available. |

For example, put the following setting in the private `filemagician.ini` or use the same PHP environment variable. Create the directory first and grant PHP read access.

```ini
FM_LIBRARY="/home/account/design-media"
```

For example, upload `library/Products/lamp.webp` or create `library/Video/Tours/shop.mp4` and select **Refresh library**. Folder paths become categories automatically. No rebuild is needed. If the workspace root is the installation directory, the same folder appears once under **Installation**.

Keep `library/.htaccess` in the installation. It denies direct web requests on Apache when overrides are enabled. On Nginx or other hosts that ignore it, block direct HTTP access and script execution under the installation's `library/` directory. The signed-in manager reads files through PHP. Use only publishable media in web roots, including project folders. Keep shared media private and separate from application credentials.

Discovery checks up to 3,000 directory entries per collection, six subfolder levels and 500 supported files. It skips hidden paths, symbolic links, hard-linked files and mismatched formats. Raster images support PNG, JPEG, GIF, WebP and AVIF with PHP format support, up to 16 MiB, 12 megapixels and 8,192 pixels on either side. With PHP DOM enabled, simple static SVGs up to 512 KiB can contain shapes and paths. Scripts, styles, links and external resources are excluded from user SVGs. Enable PHP Sodium for the signed starter animations and wordmarks. Without it, those files are omitted. Replacing a signed file does not grant the replacement the same privileges. Supported videos are MP4, WebM and OGV up to 50 MiB. Playback depends on browser codec support. GD enables smaller image thumbnails.

## Configure mail for an exported site

Enable PHP’s `pdo_sqlite` extension for the manager, exported receiver and any CLI worker. They share one `.filemagician-forms-<site hash>/mail.sqlite` database outside the public document root. The hash comes from the absolute deployment path. PHP creates the private directory (0700) and database (0600) on first use. Keep these files and SQLite journals out of source control. If SQLite is unavailable, mail and forms cannot store data.

**Upgrading from file storage or `inbox.sqlite`** starts with an empty database. The new software leaves those records untouched and skips them entirely. Stop old workers and re-export and replace `forms.php` alongside the manager upgrade so both use the same database. Keep old data private. Reconfigure connections and check templates, subscriber consent and suppression lists before enabling live delivery. Old queued messages stay in the old store.

Upload the site ZIP, including its new `forms.php` and `PHPMailer-LICENSE.txt`. Keep the exported site under the workspace you manage. In fileMagician, open **Mail → Mail settings** and enter the deployed folder relative to the workspace. Leave it blank to manage the workspace root. Choose **Open site**. The status bar shows the active site and delivery environment. **Delivery history** shows the default sender, saved connections, pending jobs and captured messages. For a subfolder, return to **Mail settings** and enable **Use connections and defaults from the project root** if the site should share its project's connections. A site connection with the same reference takes precedence. A host can provide separate defaults for local and hosted use. Both the application and receiver must have access to the private directory assigned to that deployment.

For an editor on a different subdomain, set `FM_FORM_ROOT` in the editor's private INI or PHP environment to the deployed site's actual document root. Keep `FM_ROOT` pointed at the workspace the editor may manage. The public receiver uses its own web server's document root. The two configurations must resolve the same absolute deployed folder and private sibling directory. The web processes must be able to share that directory without serving it through either document root. An install with neither shared private storage nor a common host can still collect submissions on the deployment host.

1. Open **Connections** in the Mail sidebar and select **New connection**. Create a named connection and copy its reference into the PHP form's **Mail connection reference** field if it should override the site default. The ZIP carries the reference. On the deployment host, save a connection with that reference using **Save connection** in the titlebar.
2. Choose Disabled, Capture, PHP `mail()`, authenticated SMTP, Brevo API or Postmark API. Mail offers editable SMTP presets for Brevo, Postmark, Amazon SES, SendGrid and Resend. Use the endpoint and credentials for your provider and region. Confirm the From address with the provider. SMTP uses a public DNS hostname, verified TLS, and PHP OpenSSL with outbound socket access. PHP `mail()` requires a working local mail service. [PHPMailer](https://github.com/PHPMailer/PHPMailer/)
3. Open **Transport test** and select the saved connection. Choose **Check connection**, then enter an explicit test recipient. Live transport tests require confirmation before sending a real message. **Accepted** means the local service, SMTP server or API accepted the handoff. The interface shows delivery or bounce evidence only when a transport can provide it.
4. Open **Mail Catcher** to inspect a captured message. It shows desktop or mobile HTML, plain text, headers, MIME, links and optional test attachments. Use Download EML to keep a local copy. Links open only when selected. Enter a verification or reset URL in a test message to exercise the endpoint on a local site.

On PHP's built-in server, the receiver captures intake previews by default and uses a non-deliverable placeholder recipient. Set `FM_MAIL_MODE=capture` in the public site's PHP environment for a hosted staging copy. In a Capture environment, connecting a live provider still captures tests. Set an intake test recipient to inspect submissions with a named Capture connection on a hosted site. A deployed reference that has no binding appears as disabled in the queue. The receiver stores contact submissions before it queues mail. To test a local ZIP, serve the extracted folder as its own PHP document root. Point the editor's `FM_ROOT` and `FM_FORM_ROOT` at that folder so Mail can read the receiver's private storage. Enable automatic actions separately on the deployed host.

### Design email and configure form actions

Open **Mail → Email templates** for the workspace folder that holds your Page Builder drafts. The gallery shows custom templates first, followed by 18 built-in designs. Search by name or filter by **Custom only**, **Built-in only** or a built-in category. Select a card to open it, or choose **New template** to start from scratch. Custom cards also have edit and delete buttons. Confirming deletion permanently removes the template and its saved versions. Copies in form actions and messages already queued for scheduled campaigns are unaffected.

Name the design in the editor and choose **Save template**. **Saved · Version 1** marks the first saved revision. Saving changes creates a new version. Select **Version 1** or the current version number to see saved versions, newest first, with local dates and times. Select a version for a read-only preview. Close it to keep editing, or choose **Restore version** to replace unsaved edits and save the older design as a new version. When editing a saved design, **Save as new** creates an independent copy with your edits and leaves the original unchanged. Use **Back** in the titlebar to return to the library. **Forward** reopens your draft until you choose another template. The editor URL remembers the template, active tool and preview mode. Reloading opens the latest saved version or the original starter. Save before reloading to keep your edits. The editor toolbar switches between **Content**, **Settings** and **Test & export**. In **Content**, choose **Add block** and select a component to append it. Drag the grip beside a block name to place it between cards, or click the grip for movement options. Use **Move up** or **Move down** for a single step, or **Move to top** and **Move to bottom** to jump to either end. Press **Escape** to cancel a drag. Expand **Footer link** to add a link and label. The preview on the right can show desktop or mobile HTML, plain text or source. Use `{{name | there}}` for a fallback and **Rules** for conditional blocks.

Use the **Heading** or **Paragraph** selector on a block to change its style while retaining the label, artwork and rules. Select text in a heading, paragraph or footer to apply bold, italic or underline, or clear formatting. **Design** opens an inline canvas with Page Builder’s drag handles, move, duplicate and delete controls. Click text to edit it in place. The canvas also offers strikethrough and links. Select text, choose **Insert link**, enter an HTTP or HTTPS address and choose **Apply link**. It shows field expressions while desktop and mobile previews show their sample values. Keep each field expression together when formatting.

Choose **HTML source** (the code icon) to edit the full document on the left and see the live preview on the right. The preview updates as you type without saving. Drag the divider or focus it and use the arrow keys to resize the panes. On narrow screens, the editor sits above the preview. Switch preview formats without closing the editor. Choose **HTML source** again to return to the full inbox preview.

Editing inside `<head>` keeps **Design** available. You can add a title, supported metadata and email styles, including width and color scheme media queries. The renderer filters HTML and CSS and removes scripts, external stylesheets and CSS URLs. Choose **Rendered HTML** to inspect the filtered result with sample values. The inbox header appears in desktop and mobile previews when the source editor is closed.

Changes outside the head switch to custom HTML. Keep the generated `data-if` attributes for conditional rows and the hidden `{{email.preheader}}` span to use the preheader from **Settings**. **Restore blocks** discards the custom document and returns to the preserved visual design. Body edits do not convert back into blocks. Custom markup requires PHP DOM. Allow up to 16,000 bytes for a head override or 60,000 bytes for a full document within the overall template limit.

Add a label above a **Heading** or choose **Artwork below heading** for a decorative band. Use **Highlight** for a key detail such as the total due or a delivery date. Headings and highlights retain their reading order in plain text. The **Two columns** block stacks on narrow screens in editorial and promotional designs. In reports, letters, ledgers and receipts, it keeps labels alongside their values. Use the mobile preview to check long names and links. Clients that ignore gradients show flat colors in the artwork.

Open **Settings** to change the layout, subject, preheader, accent color or plain text. Templates without a layout use Classic. The inbox preview shows the selected sender, recipient and local preview time. With no sender configured, the preview uses fileMagician &lt;hello@fileMagician.com&gt;. This does not change delivery settings. The resolved inbox preview text appears under **Preheader** in Settings. Unset addresses use examples. The example preview includes fictional values for orders, billing, events and other starter fields. Replace placeholders with fields your form supplies and check with a real sample before publishing. **Test & export** lets you choose example data or a stored submission, send a test or download the email. The editor exports HTML and EML and retains up to 12 saved versions per template. Use **Reuse a saved design** to copy another template’s accent color, one section or all its blocks. Copies are independent. Set a public publishing base URL in Page Builder so relative header or footer logo paths resolve for `{{site.logo}}`. Visual blocks use inline styles. The HTML block accepts an allowlisted set of tags and HTTP(S) links. PHP DOM enables formatted HTML blocks on the deployed receiver.

The preview blocks remote requests. For a static public HTTPS destination in a visual block, choose **Check URL** and review the exact address before confirming. The server sends a single HEAD request without cookies or redirects. This requires PHP cURL and public IPv4 DNS. A 404 or 410 indicates a broken link. Check redirects, hosts that reject HEAD, dynamic fields, query strings, fragments and HTML block links manually.

Leave **Plain text override** empty to generate text for each recipient. **Edit generated text** copies the unconditional blocks into the override and keeps their placeholders. Clear the override to pick up conditional sections and later design changes.

In Page Builder, use **Load mail connections** to see named connections, then open a PHP form's **Form actions**. Choose a field from the form for a visitor address or rule. Only the connection reference travels with the action. Add and enable actions for owner notifications, visitor replies, tags, department assignments, appointment acknowledgements, webhook notifications or downloadable receipts. Actions can match a field value or take the otherwise branch. **Load saved templates** copies the selected template into the action. Use the move controls to change the order. Shared footer actions apply to every page using that footer. Override the footer on a page to change its actions independently. Disabled actions are omitted. Save the draft and export the site again when an action or template changes. An optional thank-you page must be an HTML path within the exported site. The receiver stores the submission before processing email. Owner notifications include the submission reference even with a custom template. Configure the sender on the destination connection and use a validated visitor address for Reply-To.

On the destination host, set **Hosted form actions** to Disabled, Capture or Live under **Mail → Mail settings**. Live automatic email requires explicit activation there and a configured connection. Local development captures mail. Visitor replies allow a bounded name and site and submission metadata. They skip the site’s configured sender and Reply-To addresses, set an Auto-Submitted header and limit replies to one per address per 15 minutes. A disabled owner notification leaves the visitor’s acknowledgement independent. Review their content and recipient selection before activating live delivery.

For a webhook action, enter a **Private form webhook URL** in the destination site defaults. The handler posts the submission reference, form, page, receipt time, answers, tags and department as JSON to that one endpoint. Review the receiving service’s access to submitted data before enabling Live. Capture stores the payload in Mail Catcher. Live requests need PHP 8.2+, cURL, a public IPv4 address and HTTPS on port 443. Redirects are disabled. Deduplicate on the receiver using the `Idempotency-Key` header. Check the endpoint before repeating any uncertain handoff.

The Brevo and Postmark API connections use PHP cURL and private API tokens. Provider acceptance appears in delivery history with the returned message reference. [Brevo transactional send API](https://developers.brevo.com/reference/sendtransacemail) · [Postmark email API](https://postmarkapp.com/developer/user-guide/send-email-with-api)

### Newsletter consent and subscribers

In a PHP newsletter form, open **Newsletter consent** and enter a list reference. Set the consent wording and choose single or double opt-in. Double opt-in is the form editor's default. Leave the list reference blank to use the existing intake and signup CSV workflow. Before deploying subscriber signup, set the **Public site URL** in Mail settings so verification and unsubscribe links use the correct HTTPS origin. PHP's built-in server also accepts a loopback HTTP URL for capture tests.

Choose saved verification and welcome templates in **Newsletter consent**. Use `{{verification_url}}` or `{{unsubscribe_url}}` as the full destination of a button, social link or footer link. The receiver supplies a missing link automatically. Token values stay out of image URLs, subjects and custom HTML. Set optional local HTML pages for the result of confirmation and unsubscribe. These destinations are used only after the visitor submits the confirmation form.

In **Mail → Subscribers**, search email addresses, lists and tags, then narrow the results by exact list name or status. Select an email to view its consent history or edit its tags and status. Use **Import subscribers** in the title bar to load a CSV. **Export matching CSV** includes all matching pages in the selected sort order and keeps the full export fields even if you hide a column.

A visitor must submit consent, then explicitly confirm a double opt-in link. Verification links expire at the configured interval. The queue checks expiry and replacement before dispatch. Mail Catcher prevents live replay of subscriber links and webhook payloads. Resubmitting a pending signup can request another verification email after 15 minutes. Subscriber CSV exports include status and consent history. Import up to 500 addresses at a time, with up to 5,000 subscriber records per site. Imports skip duplicates and suppressed addresses. New addresses enter as pending without sending mail. On signup, the history keeps the most recent 24 events before subsequent status changes. Choose an exact list and the active status to export a send list. Keep historical signup CSVs separate. Complained, bounced and blocked addresses are suppressed across mailing lists within a site. Local opt-out removes a subscriber from the selected list.

### Schedule a newsletter

In **Mail → Campaigns**, select **New campaign** and choose a list, optional tag, template and named Capture or SMTP connection. Preview the eligible addresses. Check the mode, sender, start time and delay between recipients before confirming the bulk send. Use a dedicated SMTP connection approved for newsletters. The transactional API connections are excluded. Campaigns take 1–100 recipients and share the 500-job limit with other messages. A matching cron job or worker must have run within the previous hour. Live SMTP also requires a live scheduler run. The queue checks eligibility again before dispatch, enforces the chosen interval and preserves earlier unsubscribe links. Pausing or cancelling leaves any in-flight attempt alone. At 100 campaigns, creating a campaign requires a finished record old enough to remove under the mail retention setting.

### Conversations and connected mailboxes

Mail opens **Conversations** by default. Use the titlebar to compose a message or refresh the inbox. When you open a message, its actions replace Compose. The source picker starts on **Site forms**. Switch to a connected account for recent email, or choose **Connect mailbox…** to set one up.

In **Site forms**, search by sender, submitted content or reference within a folder. Select a subject to read the submission and matched replies. Use **Organize** for priority, status, labels, assignment, stars and internal notes. Mark up to 25 submissions read or unread at once, archive them, or use **Delete** to move them to **Trash**. Use **Restore to inbox** in Trash to bring a submission back. The read state is shared with Page Builder’s form inbox.

**Export conversation** downloads a private JSON file with the submission, notes, saved draft, matched replies and delivery history. Protect this file as customer data. The separate submission backup excludes conversation metadata, private connection settings, mail jobs, templates, subscriber records and campaigns. Include the private directory in your protected host backup.

Use the sidebar folders or the folder selector on smaller screens to browse conversations. The title bar’s Back and Forward buttons move through Mail views while keeping the current editor open in memory. Save your draft before reloading or leaving Mail.

Use **Compose** for a new message or open a submission to reply. Enter at least one email address in **To**. Select **Cc** or **Bcc** to add copies. Type a comma, press Enter or leave a field to turn an address into a chip. You can also paste a comma-separated list. Select a chip’s × to remove it, or press Backspace in an empty field to remove its last chip. To and Cc addresses are visible to recipients. Bcc addresses stay out of the delivered headers and Mail Catcher preview.

Use up to 50 addresses across all three fields. Repeated addresses within a field count once. Keep each address in only one field. Each live attempt counts every recipient toward the connection’s daily limit. Drafts retain all addresses, including Bcc, so keep exported conversations private.

The inbox can suggest a recipient when there is one unambiguous, validated email field. **Forward** copies the submitted answers and clears all recipients. Internal notes stay private. Review the recipients, sender and content. Use the rich-text toolbar for headings, emphasis, lists, quotes and links (Ctrl or Cmd + K). Rich messages support up to 32,000 bytes including markup. Delivery filters the markup and includes a plain-text version. You can also choose plain text or HTML source, insert a saved template as editable text, add a signature and attach one file up to 64 KiB. Each conversation and the site's standalone composer can keep one draft. Reattach files, choose a new send time and reconfirm live delivery after reopening a draft.

For scheduled messages, select Cron or Background worker. The corresponding scheduler must have run in the last hour with live delivery enabled for live messages. Scheduled times are stored in UTC.

Permanently deleting a submission deletes its local notes, draft and matched reply metadata. Site form Trash is kept indefinitely by default. To enable automatic deletion, set **Trash retention in days** to 1–3650 in site defaults and confirm. Manual processing, cron and the worker remove up to 25 eligible submissions per cleanup. The worker checks hourly. Pending intake, queued, in-flight and uncertain jobs protect the submission. Mail history, subscriber records and suppression have separate lifetimes.

#### Connect an IMAP mailbox

In **Connected mailboxes**, select **Connect mailbox** and save a unique reference, a public TLS hostname, port, username and password for an account you control. The host needs PHP cURL with [IMAPS support](https://curl.se/docs/url-syntax.html#IMAP). Configure a separate SMTP connection for sending. Up to 12 mailboxes can be saved per site.

- Use **List folders** to select a folder. **Create folder** and **Rename selected folder** change the server after confirmation. Use simple ASCII names. INBOX is reserved. Delete folders in your provider’s own interface.
- **Open inbox** opens the selected folder in Conversations. **Refresh inbox** reads the latest ten headers from the past 30 days. Search those headers by sender, subject or label. Choose **Unread** or **Labeled** to filter them. A configured sender or subject keyword adds a local label.
- **Capture** applies to outgoing mail. Opening email can mark it read on the provider. Read, unread and confirmed Delete actions also change the remote account. Delete uses IMAP UID MOVE and requires the server to identify a single Trash folder. If unsupported, move the message in the provider’s own interface. The provider controls retention.
- Open messages up to 512 KiB. The reader displays a text version when available. Use **Download EML** for the original. Reply and forward open the standalone composer using the site’s outgoing connection. Review the address and sender. Forward includes readable text only, without attachments.
- Enable **Sync INBOX with live cron or worker** separately for each account. Run the [scheduler](#process-and-retain-mail) with `--allow-live` on the destination host. One due account is checked per pass, at most once every five minutes per account. The actual interval depends on the host and number of accounts. Local capture skips automatic sync. Manual refresh connects to the mailbox even in Capture.
- The private account file retains the last complete INBOX header list and its refresh time. A failed refresh leaves the previous list available. Retry manually or let the next scheduled pass retry. Refresh after a mailbox reset or account change before opening or marking messages. Removing the connection clears its cache. Matched replies already in conversations remain there.

Replies join a conversation only when the sender matches the original recipient and In-Reply-To identifies one accepted message. Conflicting headers stay unlinked. An exact match does not authenticate the sender. Up to 40 recent matches are retained per conversation. IMAP and inbound callbacks sharing a Message-ID produce one entry. Keep the originals in your mailbox.

### Brevo and Postmark webhooks

Use a different random password for each provider. Require HTTPS and HTTP Basic authentication. Check that PHP receives `HTTPS=on` or `1`, `PHP_AUTH_USER` and `PHP_AUTH_PW`. Accept one JSON event per POST, up to 512 KiB. Delivery events must match the sending provider, a retained message ID and the recipient. Repeated events are deduplicated. Hard bounces and complaints suppress newsletters across site lists.

For Brevo, set **Brevo webhook password** to 32–128 random letters, digits, underscores or dashes. Configure [webhook authentication](https://developers.brevo.com/docs/secured-webhooks) with username `brevo` at `https://your-site.example/forms.php?brevo=1`. The receiver handles the [transactional events](https://developers.brevo.com/docs/transactional-webhooks) `delivered`, `soft_bounce`, `hard_bounce` and `spam`.

#### Postmark webhooks

Set a unique random 32–128 character **Postmark webhook password** in the deployed site defaults. Use letters, digits, underscores and dashes. Configure Postmark to POST to `https://your-site.example/forms.php?postmark=1` using HTTP Basic authentication with username `postmark` and that password. Require TLS, have the web server expose HTTPS and the Basic credentials to PHP, and restrict the route to Postmark’s published IP ranges where possible. Keep credentials out of request logs. Clearing the password disables callbacks. See [Postmark webhook authentication](https://postmarkapp.com/developer/webhooks/webhooks-overview).

To receive replies, configure a mailbox or forwarding address for your domain and route it to the [Postmark inbound service](https://postmarkapp.com/developer/webhooks/inbound-webhook). A catch-all is optional. Preserve original reply headers. The [Postmark API](https://postmarkapp.com/developer/user-guide/send-email-with-api) receives a custom Message-ID for matching replies. The provider’s separate MessageID tracks delivery events. The receiver keeps a bounded text excerpt for exact matches and discards unlinked inbound payloads. Retain your mailbox copy for manual review. Verify matching on your provider, since some services rewrite message IDs.

### Capture SMTP traffic locally

Pass the deployed development folder and its public document root to the optional listener:

```sh
node tools/mail-catcher.mjs /absolute/site/folder /absolute/document/root 1025
```

Point the development application's SMTP settings at `127.0.0.1:1025`. The listener accepts messages locally without SMTP authentication and caps each message at 256 KiB. Open the same folder in Mail Catcher to inspect or download the captured message. [Nodemailer SMTP Server](https://nodemailer.com/extras/smtp-server) · [MailParser](https://nodemailer.com/extras/mailparser)

### Process and retain mail

Transport tests attempt delivery immediately. The queue records each attempt with a redacted outcome. Manual processing attempts one due job. Request-triggered processing runs due work when a valid form submission reaches the site. Queue retries can run late on idle sites. Temporary failures use the configured interval and attempt limit. A configured live fallback is eligible only after a confirmed failure. Review uncertain jobs with your provider before sending another copy.

On hosts that support scheduled commands, set the execution method to **Cron** and run:

```sh
php /absolute/path/to/site/forms.php cron /absolute/document/root --allow-live
```

For a supervised worker, select **Background worker** and replace `cron` with `worker`. One scheduler runs per deployed site. An overlapping invocation exits successfully without processing work. Each pass takes up to five jobs and stops starting deliveries after 30 seconds. An active delivery, cleanup and mailbox sync can extend the pass. Remaining jobs stay in the queue. The worker waits five seconds before its next pass. Re-export and redeploy `forms.php` and restart any supervised worker to use these limits. Omit `--allow-live` in local or staging commands. Existing Capture jobs stay captured even when live processing is enabled. Mail shows the configured processing method, the last queue run and whether the most recent matching scheduler run allowed live delivery. An immediate test or manual retry does not renew the scheduler timestamp.

The private site database includes the queue, captures, templates, mailbox data and credentials. Rotate credentials by editing the connection and supplying new values. Mail history has a 500-job limit. Completed history is pruned as mail is queued according to the site's retention setting. **Clear captured messages** removes the test copies. **Clear finished history** removes accepted, failed, disabled and cancelled jobs. Deleting a submission removes its inbox record. Captured messages and delivery history have their own retention. Host backups of the entire private directory include credentials and message content, so restrict access to those backups.

### Back up a form inbox

**Form inbox → Download backup** exports submissions and read state as a portable NDJSON file. Keep it private. It contains submitted answers. The backup excludes mail settings, credentials, and queue history.

Before moving a site or changing hosts, download its inbox backup. Deploy to the new folder, open it in Form inbox, and use **Restore backup**. Restore merges by submission ID and keeps existing records for duplicates. Check the resulting count and read state before retiring the old site. The upload is subject to the host's PHP limits. For a large inbox, ask the host to raise those limits. Recreate mail connections privately on the destination. To retain pending jobs and mail history on the same host, ask the host administrator to make a protected copy of the original private directory while receipt and queue processing are stopped. Check the new environment's mode and sender bindings before resuming processing.

## Host requirements and troubleshooting

- PHP needs sessions, JSON and Fileinfo. Enable ZIP, Phar and zlib for archive support and GD for resized thumbnails. Use a private PHP account and local storage with working file locks, hard links and atomic rename.
- If you see **HTTPS required**, ask the host to pass the trusted HTTPS flag to PHP. If you see **Sign-in is disabled**, check the PHP error log. PHP must be able to create and write a private directory above the web root. Ask the provider to permit this if its filesystem restrictions block access. Do not put the setup code under the web root.
- The private state base is in the parent of the site's document root. For a site nested under `public_html`, `htdocs` or `httpdocs`, state lives above that outer website directory. Use `FM_ROOT` and `FM_STATE` for custom absolute paths on the same filesystem.
- Supplying either `FM_EMAIL` or `FM_PASSWORD_HASH` disables browser setup. Both must be valid to sign in that way. Keep them available for server-managed sign-in. They override credentials created through setup and are never copied into the database.
- Use `index.php` as the directory index and open the folder URL. The included `.htaccess` enables clean paths such as `login` and `api/files/node` on Apache when `mod_rewrite` and per-directory overrides are enabled. Otherwise the application automatically uses query routes such as `?route=login`; no rewrite setup is required. Existing query links work in either mode. Hosts may hide dotfiles in their file manager, so check that `.htaccess` was extracted. The application rejects explicit script URLs. Disable directory listings and public error display. Use the complete ZIP. The generated `index.php` serves the application and the browser loads styles, scripts, images and editor workers from `assets/`.
- Packaged files go directly into `assets/css/`, `assets/js/` and `assets/img/`. Reserve filenames like `fm-style.<16 hex digits>.css` for the manager. The workspace protects these files and the directories’ `.htaccess` files while allowing edits to neighboring site assets. If the site has an existing `assets/.htaccess`, merge the packaged `<FilesMatch>` block into it before deployment to preserve site rules. Apache can cache them for one year with `mod_headers` and `AllowOverride FileInfo`. With `mod_filter` it can also compress CSS and JavaScript using `mod_brotli` or `mod_deflate`. On other hosts, limit immutable caching to these hashed files. Keep signed-in pages, downloads and API responses on their existing private cache policies.
- Fingerprinted JavaScript and CSS use the packaged Apache compression rules when the host supports them. For successful directory listings of at least 2 KiB, PHP negotiates Brotli if the optional Brotli extension is available, or gzip with zlib. It falls back to uncompressed JSON when needed. No additional executable or precompressed files are required. Keep proxy caching disabled for authenticated responses and avoid adding compression to responses that combine secrets with reflected input.
- Folder browsing supports up to 20,000 names in pages of 2,048. Refresh if the directory changes while the pages load. Existing write limits still apply, including 5,000 entries per destination folder and the workspace storage quota. Search and archive operations keep their own limits.
- Private state can hold up to 8 MiB of disposable search indexes in addition to the 8 MiB thumbnail cache. No database service or background process is required for either cache.
- Upload the new assets before switching `index.php`. Keep older files available while existing tabs may still request lazy modules or a rollback is possible. Later, remove only obsolete manager files and directories from earlier releases. Preserve the shared `assets/` directory and editable `library/`.
- The application removes `X-Powered-By` from its responses. Ask the provider to disable `expose_php` and remove version banners on proxy responses and server error pages as well.
- Five failed sign-ins in five minutes temporarily block the account. Standard sessions expire after one hour of inactivity or eight hours total. Selecting **Remember me** enables a 24-hour persistent session, subject to the host’s PHP session retention. Use this option on a trusted device. Use the host's access controls and request limits for additional protection.
- For an internet-facing deployment, prefer a dedicated HTTPS hostname for fileMagician. Pages on the same origin share browser access, even when they live in separate subfolders.
- Check the host's PHP upload, POST, memory and execution limits. The default application budget is 1 GiB including recovery history and 10,000 entries. Monitor disk space. The host can change the byte budget through `FM_QUOTA_BYTES`.

### PHP OPcache

OPcache is optional. In the web [PHP OPcache configuration](https://www.php.net/manual/en/opcache.configuration.php), check `opcache.enable=1` and keep `opcache.validate_timestamps=1` so replaced scripts are detected. For immediate checks on the next request use `opcache.revalidate_freq=0`. Check that `opcache.max_file_size` is zero or exceeds the size of the deployed `index.php`. Keep the host’s file update protection in place and publish complete files atomically. CLI settings can differ from the PHP process serving the website.

The manager requires no shared cache reset, additional service or persistent worker. On managed hosting, use the provider’s PHP settings. If timestamp validation is disabled by the host, use its deployment procedure to refresh affected scripts when upgrading.

## Optional Database workspace

Open **Database → Add connection**, select the engine, fill in the fields and choose **Test connection** or **Save connection**. Enable PHP’s `sodium` extension for saved connections and the PDO driver for each engine you use. Existing profiles without a driver keep using MySQL / MariaDB.

| Engine | PHP extension | Connection details |
| --- | --- | --- |
| MySQL / MariaDB | `pdo_mysql` | Host, port (default 3306), database and credentials |
| PostgreSQL 12+ | `pdo_pgsql` | Host, port (default 5432), database, schema (default `public`) and credentials |
| SQLite 3.37+ | `pdo_sqlite` | Existing workspace-relative file ending in `.db`, `.db3`, `.sqlite` or `.sqlite3` |

You can paste a URL such as `mysql://user:password@host:port/database`, `mariadb://user@host/database`, `postgresql://user@host/database`, `postgres://user@host/database` or `sqlite:data/site.sqlite`. Choose **Fill fields** and review the imported values. Percent-encode reserved characters in credentials. Set the PostgreSQL schema separately.

Use a least-privilege account limited to the application database. For browsing, grant SELECT and, on PostgreSQL, USAGE on the selected schema. Only connect to trusted servers and schemas. Remote connections require TLS with a certificate trusted by the PHP server.

For SQLite, use a trusted database file protected from public downloads and untrusted uploads. Protect its journal, WAL and shared memory files too. Linked files and paths outside the workspace are rejected. Saved SQLite connections belong to the active workspace. A write needs filesystem permissions for SQLite’s journal files. **Applying changes edits the live database immediately.** Back up the database with an engine-aware tool before making changes. The file editor’s undo history does not cover database operations.

Use the sidebar picker to switch connections. The table list and search apply to the selected connection. Open the **Connection actions** menu to pin a connection or to edit, test, or delete a saved connection.

Saved profiles are encrypted in `database-connections.enc` in your private fileMagician state directory. Keep it and `database-connections.key` together in private backups. The state directory must be outside the managed workspace and web root. In the **Connections** sidebar, use **+** to add a profile or expand one to pin, edit, test or delete it. Pins are stored in the current browser. In the edit form, leave the password blank to retain it. Changes to the host, port or username require a password. Deleting a connection removes the saved profile from fileMagician.

Existing `FM_DATABASES` profiles still appear in the sidebar and are managed through server configuration. Server-managed profiles can set `sslCa` to an absolute path for private CAs. In PostgreSQL profiles, `schema` holds the database name and `namespace` selects a schema inside it. SQLite paths in server configuration resolve against the active workspace. An example `FM_DATABASES` value follows.

```json
[
  {"driver":"pgsql","name":"Catalog","schema":"shop","namespace":"public","user":"reader","password":"replace-me"},
  {"driver":"sqlite","name":"Local catalog","path":"data/site.sqlite"}
]
```

Browsing uses read-only transactions and serves 25 rows per page. **Find on this page** searches the displayed results, while **Filters** applies up to five column filters across the table. Switch to **Columns** to inspect types, nullability and keys. Long text previews are capped at 256 characters and binary values are shown by byte size. Tables without a primary key, or tables modified between requests, may have rows shift between pages.

Row actions in the Data grid use the database account's `INSERT`, `UPDATE`, or `DELETE` privileges on the active application table. Row editing supports PostgreSQL, SQLite, InnoDB, MyISAM and Aria. Bulk and staged edits require a transactional table. Select a row by its number, then choose **Edit**, **Duplicate**, or **Delete**. These actions require a supported primary key, including composite keys. **Insert** is also available on tables without one. Auto-increment and generated columns are managed by the database. SQLite shows the size of large binary values. To bound PHP memory use, operations that check an existing SQLite row version require each field to be at most 16 MiB. Binary data can be retained or duplicated with the row, while ordinary values, `NULL`, and defaults can be set in the form.

Table tabs show the SQL editor above the results. Use **Editor** to collapse it or **Table rows** to return to the paginated preview after running SQL. The plus button opens a standalone query tab. Table and query tabs keep their SQL drafts, results, and query history for the current page session. Open **History** from the titlebar and drag the top edge or use the arrow keys on the resize handle.

### Building and inspecting queries

The SQL editor loads the bundled Ace editor on demand. Choose **Suggest** or press Ctrl+Space for keywords, tables and columns from the current statement. **Format SQL** formats selected text or the whole draft. It handles simple statements in the workspace dialect and declines comments, backslashes, dollar quoting and incomplete quotes. **Plain text** switches editors without discarding the draft. Both editors use the same server-side statement restrictions.

**Build query** opens the visual designer. Start with a table and optionally join a second table. Choose **Left** to keep unmatched source rows or **Inner** to return matching rows only. The designer suggests matching columns from a foreign key in either direction. Review the suggestion or choose the columns manually. Select the output fields, add conditions and sort columns, and check the SQL preview. **Run in new tab** preserves the original editor contents. The designer remembers its own choices in the tab during this session. Handwritten changes in the SQL editor stay separate.

The editor accepts up to eight INNER or LEFT joins per SELECT with up to 16 equality pairs apiece. Qualify ambiguous columns with table names or aliases. Use parentheses, AND, OR, IN, BETWEEN, LIKE, DISTINCT, GROUP BY, HAVING, UNION, CTEs and single-column IN subqueries. Use named CTE columns and compare a field to another qualified field in filters. Recursive steps support multiple INNER joins, a single recursive reference, matching nonbinary types and filters without subqueries. UNION removes repeated rows. For UNION ALL, put zero in the final seed column, increment that depth by one at each step and start the recursive WHERE with a depth bound from 1 to 64. Additional top-level predicates must use AND. Branching can still produce many rows, so use a short query budget.

```sql
WITH RECURSIVE tree(node, depth) AS (
  SELECT id, 0 FROM employees WHERE id = :root
  UNION ALL
  SELECT e.id, t.depth + 1 FROM employees e
    JOIN tree t ON e.manager_id = t.node WHERE t.depth < 8
)
SELECT node, depth FROM tree ORDER BY depth, node
```

ROW_NUMBER, RANK, DENSE_RANK, PERCENT_RANK, CUME_DIST, NTILE, LAG, LEAD, FIRST_VALUE, LAST_VALUE, NTH_VALUE and aggregates can use OVER with PARTITION BY and ORDER BY. LAG and LEAD accept a positive offset. Ordered aggregates and first, last and nth values support ROWS frames such as `ROWS BETWEEN 2 PRECEDING AND CURRENT ROW`. Numeric offsets and bucket sizes are capped at 10,000. Keep base tables in the configured schema. The supported grammar intentionally excludes arbitrary functions and DDL. Use a unique ORDER BY for reliable paging. LIMIT sets a page size of 1–100, with 25 by default. Pages are fresh reads up to offset 100,000. A result can contain up to 128 columns. For example, this query includes people without a team.

```sql
SELECT people.name, teams.name
FROM people
LEFT JOIN teams ON people.team = teams.id
WHERE people.name IS NOT NULL
ORDER BY people.name ASC
LIMIT 25;
```

Use **Build query → Group and calculate** to group by selected fields, choose an aggregate, name it and set an optional threshold. Clear the grouping columns for a single grand total. COUNT, SUM, AVG, MIN and MAX run in the database before limiting rows. In the editor, use a named value such as `:minimum` in a predicate to prompt for a bound value at run time. Values are not stored with SQL drafts. Dashboard cards can share named parameters.

Separate SQL statements with semicolons. The editor sends them in order and shows each result in its own tab. **Run selection** (Ctrl/Command+Shift+Enter) runs just the highlighted SQL. Use **Stop after current** to skip queued statements. In **History**, choose **Open** to reuse a statement in a new tab without executing it.

**Explain** shows the engine’s estimated plan for one SELECT. Highlight a single statement when the editor contains several. Expand steps to inspect native planner details such as scans, indexes and estimated costs where available. The workspace explains its bounded read including preview expressions and a lookahead row for result limits. Choose **Set baseline** to compare step counts and scans on that connection. With `"allowAnalyze":true` on a trusted server profile, **Execute SELECT and measure** runs the read. PostgreSQL and supported MySQL and MariaDB versions return native execution details. SQLite shows an estimated plan and times a separate read. Enable this only on trusted databases. Reads can consume significant resources. The browser keeps up to 100 timing samples per profile while the page is open under **Activity → Query duration history**. Samples omit SQL, parameters and rows.

**Explore** groups the returned rows by column value and counts NULLs and empty strings separately. Choose a group to filter the result and **Show all** to clear it. CSV, JSON and clipboard exports use the currently displayed result without querying again. Those controls cover only returned rows. JSON preserves text representations and SQL NULL. CSV leaves NULL blank and prefixes potential spreadsheet formulas with an apostrophe. Binary data and oversized fields are previewed. To download the full result use **Export all pages**, including on previews with binary or oversized fields. This runs a new query with the same parameters from the explicit offset. LIMIT is a page size and local filters are excluded. JSON Lines can represent binary values. Spreadsheet-safe CSV uses `\N` for NULL. The transfer limits below apply and an interrupted job publishes no partial download.

Use **Cancel query** to request cancellation of the active editor SELECT and skip the remaining queue. Wait for the result. A cancellation request can race with completion. Concurrent requests require at least two available web workers. The server must expose the running statement to its owner. SQLite checks for cancellation during row scans. Sorting, lock waits and other internal work may delay a stop unless the [separate SQLite reader](#optional-monitoring-and-scheduled-reads) is configured.

**Upgrade note** — Editor SELECTs now default to **30 seconds** when the connection has no configured limit. For longer reports, choose a duration under **Query timeout** up to 30 minutes. To retain the previous default for a server-managed connection, set `"querySeconds": 1800` in its `FM_DATABASES` profile.

The optional integer `querySeconds` accepts 1 to 1,800 seconds and sets both the default and the maximum for that profile. An editor selection can shorten the profile limit. The same limits apply to query plans and exports of SELECT results. Write previews, writes, table transfers and backups keep their existing limits. SQLite waits for locks for up to four seconds or the selected budget, whichever is shorter. PHP-FPM, the web server or proxy, and the hosting provider may enforce shorter request limits.

### Database administration

Open **Admin** under the active connection. The workbench keeps the selected connection as the target throughout the session.

- **Activity** samples on demand or every 5, 15 or 60 seconds. Automatic refresh pauses in background tabs and stops when you leave this view. Compare the last 30 samples, filter active sessions and inspect locks. Query text stays on the server. Operation labels are approximate. MySQL and MariaDB show server counters, sessions with the selected default database, metadata locks and row wait information where available. PostgreSQL shows database counters and sessions, blocking process IDs and visible relation locks in the selected schema. SQLite shows page usage, journal and locking settings. It has no server session catalog.
- **Access** shows direct table grants visible to the connected account. Broader grants, membership, schema privileges and ownership also affect actual access. SQLite uses [file permissions](https://www.sqlite.org/omitted.html) and has no SQL account controls.
- **Compare** uses the current connection as the target. Select a source connection and a pair of tables. Review the unmatched names, column, index and reference differences and both definitions. Compare across engines for inspection. For matching adapters, choose supported nullable columns and plain indexes to generate SQL, or generate a basic table definition for a compatible missing table. Copy or download the script. This workflow never executes it. The comparison includes visible direct table and column grants, trigger definitions, index attributes, key actions and storage options. PostgreSQL adds ownership, row security and constraint definitions. SQLite includes index SQL, STRICT and WITHOUT ROWID flags. MySQL and MariaDB include visible check clauses, engine, collation and partitions. Check inherited access, omitted objects, and differences caused by qualified names separately. It does not infer renames, drops or conversions.

- **Recovery** shows native backup coverage and opens the relevant transfer controls on the selected connection. Save a snapshot or restore to a separate file on SQLite. Server restore rehearsals require a [dedicated recovery environment](#rehearse-a-native-server-restore).
- **Catalog** lists views for read-only browsing and pages through the accessible base-table columns independently of the diagram. The table and column search treats percent and underscore literally. Search up to 32 selected columns at a time, returning up to 25 matches per column.
- **Health** shows engine-specific storage and index counters when available. SQLite supports quick and foreign key checks. Set `"maintenance": true` on a trusted FM_DATABASES profile to review and run maintenance. Schedule locks and disk usage, and verify backups first. SQLite VACUUM affects the whole database. PostgreSQL maintenance requires the relevant ownership or privileges. The same panel lists partition details on MySQL and MariaDB, PostgreSQL owners and publication counts, and SQLite virtual tables and potential missing foreign-key indexes. Set `"replicationStatus":true` only on a trusted server profile to show server-wide channel status or replication lag when available.
- **Object plans** creates a new view or data-only table copy after review. Existing names block creation. PostgreSQL invoker views need PostgreSQL 15+. Renames, conversions, procedural templates and removals produce scripts for separate review. For ordinary SQLite columns, choose **Change column** and specify a new file. The app takes an online snapshot, rebuilds inside the private copy and checks typed rows, references, indexes, triggers and integrity before publishing it. The default conversion preserves stored values and storage classes. Choose **Exact integer ↔ text** with INTEGER or TEXT to convert canonical values that round-trip exactly. Leading zeros, overflow and incompatible storage classes block publication. Column previews sample up to 10,000 rows for NULLs and possible text truncation. Rename and conversion plans list visible same-schema dependencies to check before and after migration. SQLite and MySQL view matches use text search. Check external dependencies separately. Custom constraints on the edited field can require a native rebuild. The active file stays in place.
- **Compare schemas** inspects batches of up to 500 source tables with parents first and compares full visible object body fingerprints. It also compares database settings and visible schema grants, including PostgreSQL default ACLs and routine privileges. Additional metadata is limited to 1,000 entries per category and 512 KiB per table or schema. Review truncation warnings. Larger sources need separate review across batches. The unmatched table list is paged. Use individual table comparisons for SQL in larger catalogs. Truncated inventories and missing definitions require manual inspection. It generates supported additions for compatible targets. Check cycles, partial definitions and all manual items, then rerun comparison after isolated testing.

#### Optional monitoring and scheduled reads

Add these settings only to trusted server profiles in `FM_DATABASES`. Browser-saved connections cannot enable them.

- `"historyDays":7` keeps up to 5,000 encrypted timing and activity samples per connection and workspace within a 2 MB storage budget. Choose 1–365 days. Expired samples are hidden on read and pruned on the next write. **Activity → Server history** filters counters and query timings and can clear the history. Match the fingerprint from **Query duration history** with the 50 most frequently slow read groups. Each includes call counts, mean, 95th percentile and maximum durations. The fingerprint replaces literal values and named parameters before hashing. SQL and result rows are excluded. Set the slow duration in milliseconds and thresholds for slow reads and failures over the last 1–1,440 minutes. Zero disables a count. Alerts appear in the activity panel on refresh and use only retained samples. Clearing samples preserves alert rules. MySQL and MariaDB include cumulative table I/O counters when Performance Schema is accessible.
- `"phpCli":"/usr/bin/php"` on a SQLite profile uses a separate PHP CLI process for interactive SELECTs and plans. Use a trusted executable with the matching PHP version and PDO SQLite. The web worker can terminate that read on timeout or cancellation, even during sorting. Exports still stop at checkpoints. Allow concurrent HTTP requests to deliver cancellation. This option requires process functions and a Unix host.
- `"reportsRoot":"/absolute/workspace"` enables dashboard schedules for the matching default workspace. Use a dedicated read-only database login. Every operator authorized for the connection can see the last saved report preview. Restrict access accordingly. **Saved queries → Edit** offers 15 minutes, hourly, six hours or daily. Select a dashboard and choose a grouping column for charts. Enter a fixed value per named parameter in the schedule fields. The worker binds these values on every run. All library users can see them. Avoid secrets. Changing the query or its values starts a new schedule revision. Up to eight reports per connection can be scheduled.
- Run `php /absolute/path/to/index.php --database-reports` every five minutes with the same private host account and explicit `FM_ROOT`, `FM_STATE` and `FM_DATABASES` environment settings as the installation. Keep credentials out of shell arguments. The worker serializes each profile, skips reports that are not due and uses the normal SELECT grammar with a 30-second ceiling per query. **Saved queries** shows the latest run, including failures. Only the latest preview per enabled revision is kept on the next worker run, up to 25 rows and 64 KiB per report. Stop a schedule by choosing **Off** and saving. Run the worker again to prune obsolete previews before removing the configuration.

**Health** offers paged spatial previews for server geometry columns, including PostGIS when installed, and historical UTC snapshots for MariaDB system-versioned tables. **Count older versions** estimates history older than the selected cutoff without deleting it. SQLite maintenance includes FTS5 integrity checks and segment optimization plus R-tree checks. In **Object plans**, SQLite copies can add a unique, nonnegative, nonempty or boolean constraint. In the diagram, **Model files** saves an editable JSON draft or adds validated tables without overwriting existing drafts.

#### Advanced engine tools

Use **Object plans** or **Health** on a writable workspace. The following server administration scripts are for review in a native client. Test against a disposable copy before any operational use. Review qualified object references, account privileges, backups and free space. Only partition plans can also run through the existing isolated rehearsal. The application never starts replication, changes a live definer, applies an ownership plan or purges history.

- **MySQL → Object plans → Manage partitions** supports partitioning on the primary key, integer ranges with ascending exclusive upper bounds and a final MAXVALUE partition, adding and coalescing hash or key partitions, and removing partitioning while keeping rows. Check all unique indexes and foreign keys. The table can be rebuilt and locked. Subpartition changes and dropping individual partitions are outside this workflow.
- **Health → Map an object definer** reads the selected view, procedure, function, event or trigger. It replaces the leading definer in a proposed CREATE statement. SQL SECURITY, the body and embedded schema names stay unchanged. Use a pre-provisioned account with minimal rights. Review all references and the client delimiter, and keep the event scheduler disabled.
- With `"replicationStatus":true`, **Health → Configure a replica channel** prepares a named MySQL 8.0.23+ GTID channel with certificate verification. Set up trusted certificates, consistent starting data and credentials separately. **Health → Plan a subscription** on PostgreSQL uses a server-side libpq service and an existing slot. The proposed subscription starts disconnected and disabled without copying initial data. Review TLS, table compatibility and WAL retention before enabling and refreshing with native tools. Never paste a password into either form.
- **MariaDB → Object plans → MariaDB system period** proposes a timestamp or transaction-based system period with custom column names. **Health → Browse version history** reads a UTC snapshot, a transaction ID or all versions. For transaction-based tables, look up a transaction ID in **All versions** first. **Count older versions** estimates expired versions and offers a DELETE HISTORY statement for administrator review. Use a past cutoff. Back up the transaction registry separately for transaction-based history. No automatic purging is scheduled.
- **PostgreSQL → Recovery → Review ownership and grants** prepares per-object owner statements. Set `"ownerMap":{"app_owner":"recovery_app","report_owner":"recovery_report"}` inside `recovery` to change individual target owners in the review. Unmapped names and grant recipients keep their original identities. Inspect role memberships and create approved roles separately before applying statements. The isolated restore itself still uses the restricted recovery login.
- **SQLite → Object plans → Rewrite table constraint** adds, replaces or removes named table-level CHECK, UNIQUE and FOREIGN KEY constraints in a new file. Supported replacements include two-column ordering and uniqueness, integer bounds and a foreign key to a single-column primary key with RESTRICT, CASCADE or SET NULL. Existing inline clauses and primary keys stay intact. Check the generated SQL, choose a new file, and verify an independent recovery copy before proceeding. Complex definitions with comments or semicolons require native review.

##### Optional native SQLite cancellation

No additional software is required for the existing cooperative or isolated PHP reader. To enable in-process VM cancellation on a supported POSIX host, build [fmprogress.c](tools/sqlite/fmprogress.c) using SQLite extension headers matching the target architecture. PHP must support `Pdo\Sqlite::loadExtension`. For example, on Linux run the following in the repository.

```sh
cc -std=c11 -O2 -fPIC -shared tools/sqlite/fmprogress.c -o fmprogress.so
sha256sum fmprogress.so
```

Place the compiled library outside all web roots and workspaces in a directory only the host administrator can modify. Use a regular file without group or world write access. Add `"sqliteProgress":"/opt/filemagician/fmprogress.so"` and `"progressSha256":"<64 lowercase hex digits>"` to that SQLite profile in private `FM_DATABASES`. No binary is included in the release ZIP. Update the digest after rebuilding. An invalid configured library blocks reads. Remove both fields to return to the normal reader.

Native mode takes precedence over `phpCli` and checks deadlines and scoped cancellation markers every 10,000 virtual machine instructions on SQL editor reads. Another concurrent HTTP worker must deliver a manual cancellation. Busy waits and blocking filesystem calls can still delay interruption. This feature does not enable arbitrary SQL.

##### Optional interactive PostgreSQL debugging

Use a trusted disposable recovery server with the matching PL/pgSQL debugger plugin preloaded. Have the server administrator install `pldbgapi` in a trusted schema on the verified copy. Keep the extension schema protected against object creation by untrusted accounts. Enable `"debug":true` inside the existing isolated `recovery` configuration. The CLI needs the PHP `pgsql` extension, the same private `FM_ROOT`, `FM_STATE` and `FM_DATABASES` environment, and access to the loopback recovery port.

```sh
php /absolute/path/to/index.php --database-debug env-0 fmrecover0123456789abcdef0123 test_steps
```

Replace the example connection, generated copy name and procedure. The recovery login must own both the database and the no-argument, security-invoker PL/pgSQL procedure in the configured schema. Debug before transferring ownership. The CLI opens two local connections, uses a session-local breakpoint and runs the procedure in a read-only transaction. Use `next`, `step`, `stack`, `vars`, `break N`, `continue` and `quit`. The session ends after about 110 seconds of interactive use. Disconnecting rolls back the transaction. Local values and SQL can contain secrets. Keep terminal output private. External effects cannot be rolled back. If the debugger plugin or client fails while paused, inspect the disposable server for a stranded backend before reuse.

#### Enable account changes

For a trusted administrator installation, add the JSON field `"manageAccess": true` to the intended server profile in `FM_DATABASES`. It is off by default. Browser-saved profiles cannot enable it. Read-only projects block changes even on enabled profiles. The setting applies to every signed-in operator with access to that profile. Avoid enabling it on shared servers or profiles serving unrelated projects.

The account needs the relevant native privileges. For MySQL and MariaDB, the account catalog reads named columns in `mysql.user`, `mysql.tables_priv` and either `mysql.role_edges` or `mysql.roles_mapping`. Restrict privileges to the columns and operations required. Never give the application blanket administrative access to enable these tools. Monitoring visibility depends on server instrumentation and catalog permissions.

Choose an account and table, then select direct SELECT, INSERT, UPDATE, DELETE or REFERENCES privileges. **Review SQL** shows the statement. Apply only after checking its target. The account list excludes system and elevated accounts where detected and displays up to 500 accounts and memberships. MySQL shows locked accounts as possible roles. Inspect their existing privileges before assigning them. Role membership can grant rights beyond the active database. Role activation depends on the server. See [MySQL roles](https://dev.mysql.com/doc/refman/8.4/en/roles.html), [MariaDB roles](https://mariadb.com/docs/server/security/user-account-management/roles/roles-overview) and [PostgreSQL grants](https://www.postgresql.org/docs/current/sql-grant.html).

The Access panel can also rotate passwords, lock a login and change schema usage on PostgreSQL or database-level SELECT on MySQL and MariaDB. To allow unlock, the administrator must also provide an exact list of known login identities, for example `"unlockLogins":["report_reader@localhost"]` for MySQL or MariaDB or `"unlockLogins":["report_reader"]` for PostgreSQL. Never list a role. Visible role sources are excluded. MariaDB requires access to the account lock flag in mysql.global_priv when this feature is enabled. On shared servers leave the list unset and use native tools. Nested role paths are informational. Activation rules and broader privileges can change effective rights. When activity storage is enabled, privileged workbench actions record the operator, profile, operation, selected table and outcome. Do not rely on this optional history as a complete audit trail.

User and role creation affect the server or cluster. Use an explicit login host for MySQL and MariaDB. New passwords are entered at apply time and excluded from the preview and saved queries. Use HTTPS, verified database transport and appropriate server logging settings. [PostgreSQL warns that role creation commands can expose plaintext passwords in logs](https://www.postgresql.org/docs/current/sql-createrole.html). Use native provisioning if your environment cannot protect those logs.

### Saved queries and dashboards

Use **Save query** in a table or query tab to save the selection or full draft. Open **Library** to search, edit, duplicate, delete or reopen it. Opening in the editor does not run a draft. Each connection in a workspace can have up to 100 entries of up to 8 KiB SQL each. The encrypted library has a 2 MiB installation limit. It requires PHP sodium. Back up `database-queries.enc` and `database-queries.key` together in private state. Entries belong to a workspace and connection identity. Keep connection IDs stable. Changing the endpoint, database, namespace or account can hide previous entries.

Set a dashboard name on a supported SELECT, or choose **Chart** on a query result and **Save to dashboard**. A dashboard loads up to six cards sequentially. Cards with named parameters wait for you to enter shared values and select **Refresh cards**. Auto refresh is optional, pauses while hidden and stops when you leave. Live filters stay in the dialog. Explicit schedule values persist with the encrypted query. The worker stores its latest result preview separately. Dashboard charts default to calculations over all query pages. The database groups the result after the SQL offset, ignoring the page size. Each report page contains up to 100 groups. Open **Exact database values** to check totals and NULLs. For a point or bar preview of the rows already on screen choose **Current page**. This mode uses browser numbers and lets you inspect contributing rows. Local filters stay out of saved SQL and all-page calculations.

### Table design and data transfers

Choose **+ Table** under the active connection. Add and reorder columns, select primary key members in table order, set literal or time defaults and add named constraints. **Auto ID** requires one integer primary key. For a composite foreign key, add a pair for each column of the target primary or unique key in its original order. Review delete and update actions carefully. Cascades affect future writes. Checks support inclusive ranges, excluded ranges and comparisons between two columns. Existing SQLite tables only support checks on the new column in this editor. PostgreSQL unique keys and PostgreSQL or SQLite references can defer validation. Use NO ACTION when deferring a parent change, since RESTRICT can fail immediately. **Review SQL** shows the generated statement. Changing a field invalidates the review.

Choose **Manage constraints** for an existing table. MySQL, MariaDB and PostgreSQL support adding and dropping named checks, unique keys and foreign keys. In SQLite this workflow adds one new nullable column with a check or reference. Use **Structure** for unique indexes. The designer does not rebuild SQLite tables. The database account needs the appropriate schema privileges. Schedule DDL separately from other changes, especially on MySQL and MariaDB where schema changes can commit implicitly.

Open **Transfers** in the sidebar to work with whole tables, independently of grid filters or the current result page.

| Action | Scope and requirements |
| --- | --- |
| Export table | Select CSV or JSON Lines, prepare the file and choose **Download**. Generated columns are omitted. CSV represents NULL as `\N` and prefixes formula-like text with an apostrophe. Use JSON Lines for binary values and to preserve literal text. |
| Import rows | Use UTF-8 CSV with exact column headings and doubled quotes, or one JSON object per line with the same fields. Supply all required columns. JSON values are scalars, null or a binary object with a single `base64` property. Review the count and sample before appending. |
| Back up data | Select up to 128 related tables, including parents. The unencrypted `.fmbackup` file contains data, a column description, available table definitions for reference and a SHA-256 checksum for corruption detection. Store it securely. |
| Restore data | Prepare empty destination tables on the same engine with matching writable columns, types, nullability, automatic ID settings and primary keys. Review the destination names and counts. Uploaded SQL is never executed. Existing rows block the restore. |

Imports and restores use one transaction and require InnoDB on MySQL and MariaDB. Review checks file structure and destination metadata. The engine checks types, privileges and constraints during apply. Triggers run normally and can change other data or cause external effects. A failed import rolls back transactional row writes. Automatic ID counters can advance. PostgreSQL may require sequence ownership when importing explicit IDs. If the connection drops during apply, inspect the destination before retrying.

**Skip existing keys** checks up to 10,000 CSV or JSON Lines rows. Apply compares each decision with the preview under transaction protection. A key appearing or disappearing cancels the import, even if the totals match. Review the file again. Repeat pending skip reviews after upgrading.

Logical backups omit roles, grants, routines, triggers, custom sequences and server configuration. Only **Recover into empty database** creates supported tables from structured metadata. Test restores on an isolated database. Keep native database backups for disaster recovery, cyclic dependencies, custom sequences, specialized types and larger datasets.

CSV and JSON Lines accept up to 4 GiB and 20 million rows on 64-bit hosts. Portable backups retain their 512 MiB and two-million-row limits. Use up to 128 columns per table and 4 MiB per encoded record. Before decoding a JSON record or SQL write batch, the server counts opening brackets, opening braces and commas outside strings. It rejects more than 50,000 of these characters with HTTP 413 to bound memory use. Uploads use 512 KiB chunks before encoding. Choose **Pause upload** or retry after interruption in the same signed-in browser tab. Reopen the connection, reselect the same file and use **Resume upload**. The browser verifies all previously uploaded bytes in 4 MiB blocks. Resume after reload requires tab storage and a secure browser context. Use **Discard upload** to restart.

CSV and JSON Lines exports over 64 MiB offer retryable, numbered 64 MiB parts. Keep the review open and concatenate the parts in numeric order as binary files before opening the result. A whole-file download consumes the export. The checkpoints cover file transport. Interrupted SQL preparation or import transactions must restart. Allow for request encoding, proxy limits and timeouts. Reserve private disk space for up to eight concurrent transfers. Files in `FM_STATE/database-transfers` expire after an hour of inactivity and are cleaned up on subsequent transfers. Whole-file downloads are single use. Read-only projects allow exports and backups.

### Schedule and restore saved database backups

Backups are opt-in for administrator-managed `FM_DATABASES` profiles in the default workspace. Set `"backupRoot":"/absolute/path/to/workspace"` on each eligible profile. This path must resolve to the active workspace. It identifies the source and does not select a storage location. Named projects and browser-saved connections are excluded. Use sodium, the matching PDO driver and either SQLite3 or a compatible native `dumpPath`. Keep the connection order and identity stable. Changing the workspace, array position, server, account, database, namespace or file path can select a different catalog.

1. Open **Settings → Database backups**. Choose a connection and **Back up now**. Use **Download** to retain an independent off-host copy. Manual backups stay until removed, with a limit of ten per connection.
2. Choose hourly, every 6 or 12 hours, daily or weekly. Set both the maximum count (1–30) and maximum age (1–365 days). **Save backup settings** stores the policy. Scheduling and saved restores both start off. Turning scheduling off preserves existing copies.
3. Run the following command from cron every five minutes as the same OS user with the same private environment, including `FM_ROOT`, `FM_STATE`, `FM_DATABASES` and any TLS configuration. Use the deployed entry file and an absolute PHP CLI path. Keep credentials out of the command and cron logs.

   ```cron
   */5 * * * * /usr/bin/php /absolute/path/to/index.php --database-backups
   ```

   Each run takes at most one due backup, oldest due first. Overlapping workers skip the run. Increase the frequency if the number of profiles and dump times require it. Check the last scheduled result in Settings and monitor cron exit codes. Interrupted or failed attempts can retry after 15 minutes. A new successful scheduled backup must be published before count or age pruning occurs. A missed run, a failed source check or a manual backup does not age out the previous good copies.

   Rotation protects the last scheduled archive successfully restored and verified on this profile. Settings marks it **Restore-tested** and flags an overdue test when no scheduled copy has passed within the configured maximum age. A failed restore, manual copy or registered download cannot replace that protection. Allow **one extra archive up to 512 MiB per profile** beyond either limit. Once another scheduled copy passes, an extra generation kept solely for protection expires.
4. To enable **Allow restores from saved backups**, first configure [isolated server recovery](#rehearse-a-native-server-restore) for server databases. Mark the source trusted **before** capturing a server backup. Existing untrusted captures stay download-only. Choose an archive in Settings or **Recovery**, select **Review restore**, inspect the checksum and type the exact new destination. Settings can start recovery while the original database is offline. Each review copies the archive to a private session transfer for up to an hour. Changing the policy invalidates outstanding restore approvals. Removing a manual archive or rotating a scheduled one revokes pending restores and downloads, including staged copies in other sessions. A download already authorized can finish. After upgrading, prepare new native download tickets and saved restore reviews. SQLite verifies integrity and references and creates a separate workspace file.
5. Back up the entire private state directory, including the authenticated catalog and key. Raw archives and verification manifests in `FM_STATE/database-backups-*` are **unencrypted**. Keep private state outside the workspace and web root. Use encrypted storage and restrict directory and file modes to 0700 and 0600. Allow space for the retained set, a new 512 MiB archive, staging copies and the restored database. A local schedule alone cannot protect against losing the host.

A saved restore holds the profile's backup lock while it runs. If Settings shows a restore in progress or incomplete, check the named destination and the private audit log for server restores. A killed worker can leave a started entry without a final result. Inspect any surviving client and isolated copy before starting a new review. Never direct retries at a partial database.

**Earlier native server downloads** require explicit administrator registration. Verify provenance against a trusted independent record, confirm the engine, schema and client version, and review executable contents. Put a private regular file in `FM_STATE/trusted-archives/` named by its lowercase SHA-256 digest without an extension. Add the digest to `recovery.trustedArchives` on that profile, a list of at most ten strings. Use a PostgreSQL custom dump or a matching single-database MySQL or MariaDB dump. Do not register user uploads. Anyone with access to the backup settings for this profile can download these files. Remove the pin to withdraw access. Registered files are managed and removed by the host operator.

A pin only authenticates the selected bytes. **Restore and inspect** checks the restored catalog and counts rows. It cannot verify original data, dependencies or privileges without the original manifest. The result explicitly reports that source comparison is unavailable.

### Rehearse a native server restore

**Database workbench → Recovery** shows backup coverage before preparing a native recovery. Treat native archives and database definitions as executable, sensitive material. Enable this only for a fully trusted source, using a dedicated disposable server isolated from clients, production databases, outbound network access, replication and other workloads. The server must listen on a different loopback port. A different port alone cannot establish isolation. Never point a proxy back at the source or share the recovery account with other data.

Add the following fields to an administrator-managed PostgreSQL connection in `FM_DATABASES`. Replace the example values in private configuration. Keep both executable paths outside writable workspaces.

```json
{
  "dumpPath": "/usr/bin/pg_dump",
  "recovery": {
    "trustedSource": true,
    "restorePath": "/usr/bin/pg_restore",
    "port": 55432,
    "user": "restore_user",
    "password": "replace-with-private-credential"
  }
}
```

- PostgreSQL requires a separate login with CREATEDB, no role memberships or other administrative privileges, and access to the maintenance database `postgres`. Restore creates a new database from template0 and revokes public access to that database. When the archive contains the default `public` schema, the empty template schema is retained under a private generated name so the archive can recreate `public`. The recovery login needs permission to rename the template schema in its new database. The role owns restored objects. ACLs, tablespaces, publications and subscriptions are excluded. Set `"debug":true` inside `recovery` only for trusted PL/pgSQL procedures. **Check PL/pgSQL procedure** tests a no-argument invoker procedure in a read-only transaction on the verified copy, rolls back, and returns SQLSTATE, elapsed time and available error frames. External side effects are still possible.
- MySQL uses `mysqldump` and `mysql`. MariaDB uses `mariadb-dump` and `mariadb`. Disable the destination event scheduler. Restrict the destination account to the database pattern `fmrecover%` without grant options, public test grants or global privileges. Definers are compared without rewriting. Unsupported definers, dependencies and permissions can prevent recovery. For MariaDB timestamp-based history, add `"dumpHistory":true` beside `dumpPath` with compatible clients. Rehearsal checks implicit and named timestamp periods and historical rows for InnoDB. Transaction-based archive recovery requires native tools.

1. Pause writes and take an independent backup. Reserve space for the source archive, restored data and indexes. Recovery supports up to 128 tables, two million rows and 512 MiB of streamed verification data. Native tools have a five-minute limit each. A table without stable row ordering can fail verification even with identical data.
2. Choose **Prepare new backup**. Alternatively review a supported plan in **Object plans** and choose **Rehearse on isolated copy**. Inspect the source summary, destination name, ownership and any plan. Type the generated name exactly. For a prior capture, use [saved backup review](#schedule-and-restore-saved-database-backups). The browser cannot upload SQL for execution.
3. **Restore and verify** creates the generated database without replacing any existing database. For captures with a manifest the server verifies ordered row digests, supported keys and identity state, visible object names and mapped owners or matching definers. Checks include PostgreSQL and MariaDB sequence state, PostgreSQL constraints, defaults, view and trigger definitions, and MySQL and MariaDB foreign key columns and actions. Rehearsals run only after verification, then check the row digests again. An incomplete or rejected copy stays on the isolated server for inspection. A failed attempt consumes the review. Start a new review to retry.
4. Review dependencies, permissions, configuration, generated IDs and application behavior independently. Download the original archive before the transfer expires if needed. Limit access to the private audit log at `FM_STATE/database-recovery.jsonl` and rotate it under your retention policy. Keep or retire copies separately on the isolated server. The tool never redirects live connections or performs a production cutover.

**Ownership and grants** require a separate administrator step. Expand **Review ownership and grants** and save the plan before closing the review. PostgreSQL plans cover schema, relation, sequence, selected type and routine ownership and visible direct privileges including column grants. MySQL and MariaDB plans cover visible schema, table and column grants on the generated database. Treat all proposed statements as sensitive source material. Review each principal, pre-provision only approved roles and confirm the exact destination. Apply reviewed statements separately on the isolated copy and compare effective privileges before admitting any clients. The web application never runs the plan. A verified data copy makes no guarantee about equivalent permissions. Check inherited and default privileges, grantors, policies, external dependencies, extensions and server-wide settings independently.

### Recover into an empty destination

1. Keep an independent native backup and verify it in isolation. Use **Transfers → Native backup** to download a SQLite online snapshot, PostgreSQL schema archive or SQL dump. Treat every download as sensitive. PostgreSQL roles and other server-wide state need separate backups. Pause schema changes and nontransactional writes. Use [an isolated restore rehearsal](#rehearse-a-native-server-restore) or restore with the appropriate native tool in a separate environment.
2. For a portable recovery, use **Back up data** and select related tables including parents. Keep the resulting unencrypted file private. Only archives with structured schema metadata support fresh recovery. Existing archives still support the matching-table workflow.
3. Configure a separate, empty destination on the same engine, with a dedicated account and no concurrent writers. For SQLite, choose **Add connection → SQLite → Create a new SQLite file** and provide a simple filename in an existing protected folder. Creation never replaces an existing file. Save the connection separately. Choose **Recover into empty database**. Review the target and generated definitions. The application never executes uploaded SQL.
4. Check the original definitions against the plan. Portable recovery covers ordinary types, primary keys, plain indexes, basic foreign keys and supported automatic identities. It cannot reproduce every default, collation, sequence option, check, generated column, trigger, view, routine or grant. A PostgreSQL account without sequence read permission can still export the data, with a warning that portable schema recovery is unavailable for that table. Some tables require native recovery. Verification compares encoded rows in order and checks supported column collations. Prefer primary keys for stable ordering. Independently check schema equivalence.

   Fresh recovery supports SQLite BINARY, NOCASE and RTRIM, MySQL and MariaDB charset and collation pairs available on the destination, and PostgreSQL catalog C, POSIX or a matching database default. Older archives can recover simple SQLite declarations and explicit MySQL or MariaDB column collations when unambiguous. If the review names an uncertain column, use native recovery or prepare matching empty tables with the intended comparisons and choose **Restore data**. The matching-table workflow leaves comparison settings to the administrator.
5. **Create and verify** checks that the destination is still empty and compares restored rows before committing. SQLite also checks integrity and references. On MySQL and MariaDB a failed operation may leave new empty tables because DDL commits separately. Inspect interrupted operations before retrying. Never switch the application to a recovered database until you have checked dependent objects, permissions, generated IDs and application behavior.

For a trusted standalone SQLite file choose **Transfers → Restore SQLite snapshot** on a SQLite profile. Supply a new workspace path, verify the SHA-256 against a trusted copy and review the integrity and foreign-key checks. Use a consistent snapshot with committed WAL contents included. The app cannot detect missing changes from a sidecar WAL. Existing files and journal names block publication. Add the new file as a separate connection. Allow space for private temporary copies. Native SQLite exports require PHP SQLite3. For server exports, configure an absolute `dumpPath` to a trusted `pg_dump`, `mysqldump` or `mariadb-dump` executable on the matching FM_DATABASES profile. Keep the program outside writable workspaces. This requires process support and a compatible client version. The child process receives the database credential in its environment. Use a private host account. Downloads remain subject to the 512 MiB transfer limit. A snapshot checksum detects file changes and does not establish who created the file.

**Export table** supports column filters. Enable **Identify failed row** for slower single-row inserts in one transaction and an exact failing data record number. CSV import can remap headings, convert Windows-1252 or ISO-8859-1 with iconv and use a custom NULL marker. Duplicate keys reject the batch by default. Skip mode checks complete primary keys for up to 10,000 records. Existing values are preserved. Other unique conflicts or invalid rows can still reject the import. Review the actual counts after applying.

### Reviewing changes and inspecting structure

The row form offers expandable text, JSON validation and formatting, a local GeoJSON coordinate preview, single and composite foreign-key lookup, and binary downloads up to 16 MiB. Transactional tables support one large binary replacement up to 16 MiB per row save via 512 KiB chunks. Inline values share a 1 MiB encoded request limit. Column and server packet limits still apply. Reopen the row after a concurrent change.

The editor previews single-table `INSERT INTO … VALUES`, `UPDATE … SET … WHERE`, and `DELETE FROM … WHERE` on InnoDB, PostgreSQL and SQLite. Use double quotes for PostgreSQL and SQLite identifiers. For computed SQLite defaults, omit the column on insert. Use literal values and a column list for INSERT. UPDATE and DELETE require a supported primary key and a WHERE clause. Each preview covers up to 250 rows in the target table.

Select **Review transaction** to inspect all writes from that SQL run together. **Apply transaction** rechecks the reviewed rows, applies the writes in order, and commits once. If validation or any write fails, the transaction rolls back. UPDATE and DELETE only affect the rows matched in their previews, so a later statement cannot target rows first inserted by the same transaction. Trigger side effects on nontransactional tables follow the database engine's rollback rules.

Use **Objects** to inspect triggers on all four engines, procedures on MySQL, MariaDB and PostgreSQL, and scheduled events on MySQL and MariaDB. Triggers run through changes to their target tables, and cursor declarations appear in their procedures. Run an existing procedure with IN parameters using **Execute procedure**. Use the event’s definer account to enable, disable, or reschedule it. Open a supported event body in the SQL editor for immediate review and execution under the current database account. Object actions run separately from SQL write transactions and require the database account’s privileges.

Select **Edit SQL** to change the body of a trigger, event, or procedure while retaining its existing signature and settings. **Review changes** shows the current and proposed definitions side by side. Apply event changes directly on MySQL and MariaDB, and apply trigger and procedure body changes directly on MariaDB 10.6.1 or later using the definer account. On MySQL, copy the reviewed trigger or procedure replacement SQL and the current definition for a planned replacement.

SQLite trigger bodies are replaced in a transaction. PostgreSQL supports reviewed replacement for SQL and PL/pgSQL procedures with editable bodies, and trigger functions used by a single trigger. Applying requires ownership in the selected schema. Shared trigger functions are available for review and copying. PostgreSQL procedures run inside a transaction and cannot commit or roll back independently.

Use **Schema** in the Database toolbar to open the ER diagram. **Model tables** adds local draft tables, fields and references and exports CREATE TABLE statements for review. The draft exists only in that diagram tab. Export it before closing and check the referenced types and key order. Select a connection, search tables or columns, and open a table by clicking its name. Foreign-key lines represent constraints within the configured database. Large diagrams show up to 120 tables and report when metadata is truncated.

In a table’s **Structure** view, open **Stage schema changes**. Add nullable columns, rename or drop columns, and add, rename, or drop indexes. Composite indexes use the selected column order. Review the generated statements with **Preview SQL**, then choose **Apply changes**. Apply requires the database account’s DDL privileges. A schema change detected after preview requires a fresh review. Dropping a column permanently deletes its values. Schema editing supports PostgreSQL, SQLite and InnoDB, MyISAM and Aria on MySQL 8.0+ or MariaDB 10.5.2+.

PostgreSQL table definitions are reconstructed for inspection and may omit deployment details. SQLite restricts column types on STRICT tables. Primary key changes and constraint-owned index changes that require a SQLite table rebuild are unavailable. Renaming an ordinary SQLite index recreates it transactionally. Partial and expression indexes cannot be renamed here.

Open **Structure** on a table or **Details** on an ER diagram card to inspect columns, defaults, indexes, foreign keys, and the table definition when available. Structure links end in `/tables/<table>/columns`. A diagram with an open inspector uses `/schema/entity/<table>`.

Database links restore the selected connection, table, view, page, and sort, for example `/database/db/shop/tables/orders?page=2`. Row action links such as `/database/db/shop/tables/orders/rows/23/edit` open the form. Composite row identifiers and names that cannot fit in one safe path segment stay in the query string. Mutations run only when the form is submitted. A row changed since the form opened must be reopened before it can be saved or deleted. Use browser Back and Forward to revisit views. Credentials, SQL drafts, query results, and filter values stay out of the address bar. Opening a query link in a fresh page opens the editor without running SQL.

## Optional activity storage

The editor works without SQLite. On a fresh installation, setup checks PHP’s `pdo_sqlite` extension and write access to both manager databases. To choose private files instead, set `FM_SQLITE=0` before setup. The setup choice is recorded in `state/storage-mode`. Existing file accounts and settings stay in place even when SQLite becomes available. No credentials or settings are imported.

Keep the private state directory outside every web root and workspace. Use directory mode 0700 and file mode 0600. Do not expose it through a web server alias. Hosted setup and recovery codes use short-lived private files in either mode. File mode uses `account.json`, `settings.json`, `workspace.json`, `projects.json`, `login.json`, `account-attempts.json` and `recovery-attempts.json` as needed. Login, password change and recovery each have separate attempt limits shared across projects and browser sessions.

**Settings → Storage** identifies the account and application stores. Change the application time zone here or override it with `FM_TIMEZONE`. Environment variables take precedence over private INI values, which take precedence over saved settings. Keep bootstrap paths, server policies and externally managed credentials in the environment or private INI. Server-managed accounts select their settings store when application settings are first saved.

**Backup and recovery** — Keep the marker, account and settings together. Back up both manager databases and private files during a quiet period. A user database snapshot contains sign-in and backup code hashes. If an installation depends on SQLite, disabling the extension or losing a required database blocks access. If `storage-mode` is missing and `users.sqlite` contains an account or cannot be checked, sign-in with `account.json` is blocked. Restore the original storage, permissions and PHP configuration. Never delete the marker to switch modes or force setup.

| Database | Scope and contents | Default retention |
| --- | --- | --- |
| `state/system.sqlite` | Application time zone, workspace, projects, login and recovery limits, sessions, activity, errors, sign-ins and retention policies | Activity and errors 30 days, sign-in and account events 90 days, expired sessions removed |
| `state/users.sqlite` | Local email, password hash and backup code hashes, editor preferences, workspace bookmarks, recent paths and recovery indexes | Last 100 recent files per workspace, no age limit |
| `mail.sqlite` | One per [deployed site](#configure-mail-for-an-exported-site), shared by its receiver, worker and Mail | Captures 7 days, finished delivery history 30 days, submissions kept indefinitely |

**Upgrading** leaves the old `database.sqlite` untouched. Sign in again. The new manager databases start empty. Previous logs, bookmarks and editor preferences are not imported. The recovery index rebuilds from existing private recovery files on the next history lookup. Each site's existing `mail.sqlite` remains in place. Redeploy exported receivers and workers to pick up the new cleanup behavior.

Open **Settings → Storage** and select a database. For Mail, enter the site folder relative to the workspace and choose **Refresh**. Leave it blank for the workspace root. Inspecting a folder without mail data does not create a mail database. Module space includes indexes when SQLite provides `dbstat`. Otherwise **Est. data** estimates payload sizes from up to 128 records per table. Reusable pages are still part of the database file. These sizes and snapshots are separate from the workspace quota.

- **Save retention** changes the policy for the next cleanup. The two manager policies apply across the installation. **Server → Storage & account** still applies the activity log limit immediately. Sign-ins and periodic logging remove expired system records and enforce a ceiling of roughly 50,000 events across all categories. Opening files triggers daily recent-file cleanup when due.
- **Clean up** runs the selected policy immediately. Set recent files or read submissions to 0 to disable age-based deletion. Enabling read submission cleanup removes eligible submissions and their conversation metadata, including notes. It skips unread submissions, drafts, pending intake, queued jobs, retries, in-flight and uncertain deliveries. Subscriber records, consent, suppressions and unsubscribe links are preserved. Each pass checks up to 1,000 subscription links for expired verification tokens. Submissions and scheduled workers trigger site cleanup when due, at most once daily. Enqueuing mail also prunes expired completed jobs and captures.
- **Create backup** writes a private `backup-<role>-<timestamp>-<random>.sqlite` snapshot beside the selected database. Protect copies like the originals and remove old snapshots after transferring them off-host. Mail backups include credentials and message content.
- **Check integrity** runs SQLite integrity and foreign key checks. **Compact** rebuilds the selected database to reclaim unused pages. Back up first, ensure sufficient free disk space and use a quiet period because compaction can block writes.

Set `FM_METADATA_INDEX=1` to opt into disposable SQLite caches for text search and checkpoint status. This can speed up repeated status checks on large local workspaces. Leave it unset for the default file search cache and fresh checkpoint hashes. The option requires `pdo_sqlite` and has no effect with `FM_SQLITE=0`. It does not change account storage, quota enforcement or publish verification.

For file-backed accounts, `FM_SQLITE=0` disables optional manager databases. Mail and Forms still require `pdo_sqlite` and use a separate site database. File-only recovery reads the private recovery metadata directly. Open **Server → History** to search retained versions and trash, compare text, restore items or purge stored copies directly from private storage. Recent files and bookmarks are stored in the current browser and are removed when its site data is cleared. They do not sync to SQLite or other browsers. Fix any storage errors before enabling SQLite again. Existing database files remain private. On the next history lookup the index catches up with saves and deletions made in file-only mode. Activity events are not reconstructed for that interval.

For command-line checks and backups, omitting the role selects `system`. Use the same path settings as [CLI recovery](#optional-command-line-recovery).

```sh
php index.php check system
php index.php backup system
php index.php check users
php index.php backup users
```

The backup command prints the snapshot path. Copy it off the host and protect it like the rest of the private state. This snapshot covers SQLite data only. Back up the entire private directory with application writes paused to preserve the files, recovery copies and account together.

## Archive and staging jobs

Explorer runs ZIP creation, extraction, workspace backups and test restores as jobs. Staging runs plans, copies and comparisons the same way. The progress panel shows the current phase and item counts when known. **Cancel** stops at a safe point. A completed commit stays completed. Publishing a staging copy and rolling it back still require explicit confirmation.

On shared hosting, keep the tab open. Without a scheduler, the tab advances one batch at a time. Reload the same tab in the same signed-in session to resume. If the tab was closed, starting another job in the same workspace and session offers recovery by reloading. Another session cannot take over. An abandoned job expires after 30 minutes. The next worker pass or job start can clear it. A staging plan is valid for 15 minutes. Use it before starting another job, which replaces the previous result.

For unattended processing, run the following command once a minute under the web account. Use the same absolute workspace and private state paths and the same project, quota and exclusion settings as the web application.

```sh
FM_ROOT=/srv/site FM_STATE=/srv/private/filemagician php /srv/editor/index.php --workspace-jobs
```

Schedule one invocation per workspace. Append the approved project slug for a managed project, for example `--workspace-jobs example`. For archives in a staging copy append its staging ID after the project slug, or use `--workspace-jobs - STAGE_ID` for the default project. A recent worker heartbeat makes the browser poll for progress. After 75 seconds without a heartbeat it resumes processing. Overlapping worker passes skip the busy workspace.

Allow space in private state for temporary ZIP copies, extracted files and staging originals. Keep state on the workspace filesystem with hard links enabled. A downloaded backup stays private until replaced or cleaned by the scheduler. Download access expires with the job. If a job times out, review the error, check free space and PHP limits and retry with a smaller selection. Check Staging for any incomplete copy that could not be removed safely.

## Backup and upgrade

Daily update checks are on by default. Turn them off for this browser in **Settings → Updates**. The arrow beside the footer version lets you check manually at any time. Checks require PHP cURL and outbound HTTPS to `api.github.com`. The server requests the public release list without sending the installed version, credentials or workspace data. It caches the latest result in private state across projects and contacts GitHub at most once every two minutes. Failed checks keep the last known update visible. If outbound access is blocked, review [published releases](https://github.com/RN-Kushwaha/fileMagician/releases) directly.

To run the daily check in the background, optionally schedule `php /absolute/path/to/index.php --check-updates` hourly under the web account. Set the same absolute `FM_ROOT` and private `FM_STATE` paths in the cron environment. The command skips overlapping checks and attempts less than 24 hours apart. It fetches only the public release list, with a six-second timeout and 1 MiB response limit. A failed attempt exits with code 1 and keeps the last successful result. The command never installs an update. Browser checks remain available without cron. To rely on cron alone, disable daily checks in each browser.

**Explorer → Backup & verify** downloads workspace files as a ZIP. **Test restore** extracts a downloaded ZIP into a temporary private folder, checks file contents against the archive, and removes the test copy. It leaves live files alone. The ZIP excludes application state, database contents, protected application files, Git metadata, and symbolic links. Continue backing up the private state separately.

### Install a signed update

Use a trusted package with both publisher public keys embedded. Unsigned and legacy single-key installations need one [manual upgrade](#manual-upgrade) first. Site owners never need a signing seed or GitHub secret.

The installer accepts a replacement release key authorized by the same offline recovery key at a higher generation. It can skip generations and rejects older generations once upgraded. Restoring an older entry from backup also restores its older trust settings. After a compromise warning, pause updates and verify the replacement release through an independent trusted channel. A checksum from the same download location alone cannot establish authenticity. See [publisher recovery](README.md#recover-or-rotate-a-release-key).

Open the footer update panel, check for updates and review the release notes. Choose **Install update** within five minutes of signing in. If prompted, sign in again, reopen the panel and retry. Save open work before choosing **Reload**. Avoid concurrent deployments or external edits to the application during an upgrade.

The server needs PHP Sodium, ZIP, cURL, a matching PHP CLI executable, enabled process functions, writable application directories, hard links, and private state on the same POSIX filesystem. Allow 128 MiB of free space and HTTPS to `github.com` and GitHub’s `release-assets.githubusercontent.com` or `objects.githubusercontent.com`. Hosts with restricted OPcache invalidation or unsupported layouts should use the manual procedure.

The updater verifies the signature before opening the ZIP. It adds missing hashed assets without replacing existing files. It backs up the only file it replaces, `index.php`, in private state as `app-backup-<id>.bak`. It leaves previous assets, uploaded files, the entire media library, settings and databases in place. Copy any desired new starter media separately after checking for conflicts. Modified application code, changed server rules, notices, site icons or conflicting asset contents stop the switch.

If the startup or file checks fail after activation, the updater restores the old entry automatically. An interruption during the switch triggers recovery on the next request. Reload after recovery. If PHP cannot start or recovery detects an outside change, stop deployment, preserve both copies and compare the current file with the private backup before restoring the known-good entry at the same path. The pending update journal in private state identifies the backup and both SHA-256 digests. Keep the older hashed assets for rollback. Retain independent backups of client data. Startup checks cannot detect every later application fault.

### Manual upgrade

**Save ZIP to device** saves the published `fileMagician.zip` to your device. It does not change server files. Download the accompanying `fileMagician.zip.sha256` from the same release and compare the checksum before extracting. Never unzip a release over the running installation.

Before upgrading, back up the installation’s `library/` separately, including custom categories and replacements. After extracting the new release, merge your media back into the same relative paths. Keep the new `library/.htaccess` and signed starter SVGs. Check filename conflicts before overwriting anything, then select **Refresh library**. Renaming or removing files can break existing drafts.

Back up the entire private folder before an upgrade. Keep separate backups off the hosting account. To upgrade, replace the application files in a clean directory at the **same absolute path**. Leave the private folder in place. Remove the old application from the site before extracting the new ZIP so obsolete scripts and the old `src/` and `lib/` directories cannot remain accessible. If a returning installation asks you to create an account, stop and verify the original path and storage permissions first.

For a previous release with a `public/` document root, keep the old installation and its `storage/` directory outside the site while migrating. Reuse its private workspace and state through the path settings above. Preserving the resolved workspace path keeps the old recovery history available.

## Optional command-line recovery

Installation and sign-in do not require shell access. The compiled entry point also provides recovery in CLI mode. Run these commands from the extracted application directory. Set `FM_ROOT` to the same managed directory used in the browser and `FM_STATE` to the installation's private `state/` directory.

```sh
php index.php
php index.php restore RECORD_ID
```

A restore consumes the record. The parent folder must exist and the destination must be free. Move the current version aside before restoring an older version.
