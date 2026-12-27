# Install fileMagician on shared hosting

You need an HTTPS site, PHP 8.4.1 or newer in the 8.x series, and a hosting file manager that can open the folder above the website directory. The ZIP includes the built assets. The standard setup needs no terminal, database, separate installer, or environment file. To give the editor its own hostname while managing your main site, follow [the subdomain setup](#install-on-a-separate-subdomain).

## First launch

1. In your hosting panel, select the PHP version and enable HTTPS. Create an empty subfolder such as `public_html/filemagician/` within the site you want to manage.
2. Upload **fileMagician.zip** there, extract it and remove the uploaded ZIP. Check that `index.php`, `.htaccess`, `favicon.ico`, `assets/`, `LICENSE.txt` and `THIRD-PARTY-LICENSES.txt` are together. Keep all subfolders under `assets/` intact. If your panel adds a containing folder, use its URL.
3. Open the folder in your browser, for example `https://example.com/filemagician/`. The sign-in page will show **Create your account** and the location of a private setup code.
4. In the hosting file manager go up one level from `public_html`. Open the folder named on the page, then its `state` directory. Open the randomly named file beginning with `setup-code-` and copy the code into the form. Keep **Site document root** or choose **Site subfolder**, click **Browse folders**, and select **Use this folder** once you reach the right directory. Enter your email and a unique password twice, then select **Create account**. Save the eight one-time backup codes shown on the next screen before continuing.
5. Sign in. The Explorer lists your site's existing files. Create and download a small test file to verify that PHP can write to the site, then remove it.

The code proves access to the hosting account. It expires after 30 minutes. Reload the sign-in page to generate a fresh code after expiry. Creating the account removes the code and disables setup. The app stores only the email and password hash in `state/account.json`. Share neither the code nor the private account file.

## Install on a separate subdomain

This example serves fileMagician at `https://editor.example.com` and lets it edit the live files for `https://example.com`. The editor gets its own browser origin. Its PHP process still needs filesystem access to the main site's directory.

1. **Find the main site's document root.** In your hosting panel, open the domain settings for `example.com` and copy the full filesystem path. Your main site might use `/home/account/public_html`. Back up the site before editing live files.
2. **Create the editor subdomain.** Add `editor.example.com` with its own document root, such as `/home/account/editor.example.com`. Choose a directory outside the main site's document root so the main site does not also serve the editor from a subfolder. Enable HTTPS, redirect HTTP to HTTPS, and select PHP 8.4.1 or newer in the 8.x series.
3. **Create a private state directory.** In the hosting file manager, create `/home/account/filemagician-private/state`. Keep it outside both document roots and on the same filesystem as the managed site. The editor's PHP process needs write access. Keep this folder private to the hosting account and its PHP process.
4. **Extract the release in the editor document root.** Upload `fileMagician.zip` to `/home/account/editor.example.com`, extract it, and remove the uploaded ZIP. Confirm that `index.php`, `.htaccess`, and `assets/` are directly inside that document root.
5. **Set the workspace and state paths.** Open the editor's setup page and create `filemagician.ini` at the exact private path it shows. Use the hosting file manager and substitute the absolute paths from your hosting account. You can also supply these values through your host's PHP environment settings.

   ```text
   FILEMAGICIAN_ROOT=/home/account/public_html
   FILEMAGICIAN_STATE=/home/account/filemagician-private/state
   ```

   The second value points to the state directory itself, including `/state` in this example. Reload the setup page after saving the INI. The PHP environment overrides individual INI settings. A shell export only affects processes launched from that shell, and fileMagician does not load `.env`. [PHP-FPM configuration](https://www.php.net/manual/en/install.fpm.configuration.php#clear-env)

6. **Create your account.** Open `https://editor.example.com`. In the hosting file manager, open the file beginning with `setup-code-` in `/home/account/filemagician-private/state/` and enter its one-time code along with your email and password, then choose **Create account**. Save the eight one-time backup codes shown after setup. Setting `FILEMAGICIAN_ROOT` fixes the workspace in your host's configuration, so the browser's workspace picker is unavailable.
7. **Verify the workspace before editing.** Sign in and open **Server → Server information**. Confirm that **Workspace** shows the main site's document root. In Explorer, create a temporary text file, save a short line, and reopen it. Confirm in the hosting file manager that the file lives under the main site's directory, then remove it.

### If the host blocks cross-directory access

- If **Workspace** points to the editor's directory, check `FILEMAGICIAN_ROOT` in the private INI and any override in the PHP environment. If the setup code appears in the default state folder, check `FILEMAGICIAN_STATE` before creating the account.
- If you see **Sign-in is disabled**, files are missing, or saves fail, check the editor site's PHP error log. Ask support to confirm the editor's PHP process has read access to its own installation and read and write access to the main site's document root and private state directory. Ask about `open_basedir` or account isolation if permissions look correct. Request access only to the specific directories this setup needs. [PHP filesystem restrictions](https://www.php.net/manual/en/ini.core.php#ini.open-basedir)
- If your host cannot grant access across those directories, the [standard subfolder setup](#first-launch) can manage the main site on that host. A separate editor origin requires a hosting plan that supports this layout.

If you already use fileMagician in a subfolder, back up its private state before moving. Set `FILEMAGICIAN_STATE` to the existing private state directory to retain your account and history. If you move the state directory too, use its new absolute path. Sign in again on the new hostname. Once the new install is verified, disable access to the old one.

## Optional system terminal

The shared-hosting release keeps **System** disabled by default. To enable it there, use an existing web terminal with its own authentication and access controls.

1. Choose a trusted provider that explicitly permits embedding by your fileMagician site. Use a separate hostname and a restricted account. Configure the provider's working directory and tools independently. To edit the same files, it must have access to the same workspace. Keep the private state folder and application credentials out of that account's reach.
2. Set `FILEMAGICIAN_TERMINAL_URL` in the PHP host environment, for example `https://terminal.example.com/session/`. Use a lowercase hostname, optional port and simple path. Omit credentials, session IDs, query strings and fragments. Apply the setting and reload fileMagician. Remove the variable to disable the panel for subsequent page loads.
3. Select **Terminal → System**. The provider loads only when selected. Sign in and check the current directory with `pwd`. Changes made by the provider bypass fileMagician's history, locks and quota checks. Save pending edits first and refresh the explorer after external changes.
4. Sign out of the provider separately. Closing the panel or signing out of fileMagician does not guarantee that remote processes or the provider session end.

The source checkout has a built-in local shell under `make dev`. See [the local setup](README.md#system-terminal). To use an external provider in development, start with `FILEMAGICIAN_DEV_TERMINAL=0` and set `FILEMAGICIAN_TERMINAL_URL`. Local HTTP providers require distinct `localhost` and `127.0.0.1` hostnames.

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

The browser text editor and Explorer uploads stage changes for **Review & Publish** on hosting. Local saves and uploads take effect immediately on the loopback PHP development server. Set `FILEMAGICIAN_SAVE_MODE=review` to try the hosted workflow locally.

Use **Publish queue** in the Explorer to review and publish up to 20 staged files together. The queue and the last ten published batches live in the workspace's private recovery storage. Rollback restores overwritten files and removes new files from that batch. If a file was edited after publication, rollback stops before changing any files. The workflow uses PHP filesystem operations and needs no Git, shell access, or SQLite. Existing file operations outside text saves and Explorer uploads use their separate flows.

Existing installs retain their current folder until you use **Settings → Workspace**. Select **Site document root** or use **Browse folders** to select an existing, PHP-writable subfolder, then choose **Save and switch**. The app saves the choice in private state and opens the selected workspace. Files and recovery history stay where they are. Reload other open fileMagician tabs before making changes.

`workspace.txt` was the older hosting-panel configuration method. The app reads existing copies until a workspace is saved through Settings. An explicit `FILEMAGICIAN_ROOT` in the PHP environment takes precedence and makes the Settings control read-only. Use that environment option to manage a directory outside the site. Keep state outside the managed folder and all web roots, on the same filesystem as the managed directory. Do not expose private state through a web-server alias or another hosted domain.

## Work with saved projects

The default workspace, file editor, image editor, and database tools are available without a saved project. Open **Projects** from the titlebar when you want separate workspace tabs. Enter a name, choose **Browse folders**, then select **Use this folder** and **Add project**. You can also type a path relative to the approval directory shown on the page. On shared hosting, that directory is the site's document root, or the directory configured with `FILEMAGICIAN_ROOT`.

Choose **Open workspace** to open a project in a new tab. Project URLs use a readable slug such as `?project=test-repo`. If a slug is taken, a number is added. Existing project links still work. Removing a project closes its links and leaves the files in place. Files reachable in the default workspace remain available there.

Choose **Edit** beside a saved project to rename it or select a different folder. Renaming keeps the project link and open editor tabs working. A folder change keeps the project link and blocks saves from old tabs. Save your work before changing the folder, then reopen the project from the picker.

Click the project name or folder path in Explorer to edit the project, open another approved workspace in a new tab, or manage projects. Server-managed projects can be edited through the server configuration.

Open **Notes** from the bottom bar in Explorer or Projects. The drawer opens the project notebook in a project tab and offers **Account notes** in the notebook selector. Account notes are available across project tabs and from the Projects page. The toolbar supports headings, lists, links, tables, columns, image uploads, and pasted images. **Video** accepts direct HTTPS MP4, WebM, and Ogg URLs and opens YouTube or Vimeo previews when you click their cards.

Edits autosave to private state outside the web root and project files. Each notebook can store up to 2 MiB, including embedded images. **Download HTML** and **Download JSON** include formatting and unsaved edits. Use **Import JSON** to restore a fileMagician notes export, including older plain-text exports. If another tab saves first, you can download your draft or load the saved copy.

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

To approve projects in separate site directories outside the approval directory, set `FILEMAGICIAN_PROJECTS` in the editor's PHP environment. Each name maps to an absolute path or an object with `root` and `mode`. Existing path-only entries keep the environment's default. The host must give the editor's PHP process access to each directory. All approved directories must be on the same filesystem as the private state directory. When this variable is set, workspace tools require one of the projects approved by the host.

```text
FILEMAGICIAN_PROJECTS={"Main site":{"root":"/home/account/public_html","mode":"live"},"Store":{"root":"/home/account/store.example.com","mode":"readonly"}}
```

The installed CLI recovery command uses explicit PHP environment settings because it has no web document root.

## Configure mail for an exported site

Upload the site ZIP, including its new `forms.php` and `PHPMailer-LICENSE.txt`. Keep the exported site under the workspace you manage. In fileMagician, open **Mail** and enter the deployed folder relative to the workspace. Leave it blank to manage the workspace root. In a subfolder, enable **Use connections and defaults from the project root** if the site should share its project's connections. A site connection with the same reference takes precedence. A host can provide separate defaults for local and hosted use. Both the application and receiver must have access to the private directory assigned to that deployment.

For an editor on a different subdomain, set `FILEMAGICIAN_FORM_ROOT` in the editor's private INI or PHP environment to the deployed site's actual document root. Keep `FILEMAGICIAN_ROOT` pointed at the workspace the editor may manage. The public receiver uses its own web server's document root. The two configurations must resolve the same absolute deployed folder and private sibling directory. The web processes must be able to share that directory without serving it through either document root. An install with neither shared private storage nor a common host can still collect submissions on the deployment host.

1. Create a named connection and copy its reference into the PHP form's **Mail connection reference** field if it should override the site default. The ZIP carries the reference. Bind it on the deployment host by creating a connection with that reference in Mail settings.
2. Choose Disabled, Capture, PHP `mail()`, or authenticated SMTP. Mail offers editable SMTP presets for Brevo, Postmark, Amazon SES, SendGrid and Resend. Use the endpoint and credentials for your provider and region. Confirm the From address with the provider. SMTP uses a public DNS hostname, verified TLS, and PHP OpenSSL with outbound socket access. PHP `mail()` requires a working local mail service. [PHPMailer](https://github.com/PHPMailer/PHPMailer/)
3. Choose **Check connection**, then enter an explicit test recipient. Hosted mail and SMTP require confirmation before sending a real message. **Accepted** means the local service or SMTP server accepted the handoff. The interface shows delivery or bounce evidence only when a transport can provide it.
4. Open **Mail Catcher** to inspect a captured message. It shows desktop or mobile HTML, plain text, headers, MIME, links and optional test attachments. Use Download EML to keep a local copy. Links open only when selected. Enter a verification or reset URL in a test message to exercise the endpoint on a local site.

On PHP's built-in server, the receiver captures intake previews by default and uses a non-deliverable placeholder recipient. Set `FILEMAGICIAN_MAIL_MODE=capture` in the public site's PHP environment for a hosted staging copy. In a Capture environment, connecting a live provider still captures tests. Set an intake test recipient to inspect submissions with a named Capture connection on a hosted site. A deployed reference that has no binding appears as disabled in the queue. The receiver stores contact submissions before it queues mail. To test a local ZIP, serve the extracted folder as its own PHP document root. Point the editor's `FILEMAGICIAN_ROOT` and `FILEMAGICIAN_FORM_ROOT` at that folder so Mail can read the receiver's private storage. Live form notifications and acknowledgement actions are separate roadmap features.

### Process and retain mail

Transport tests attempt delivery immediately. The queue records each attempt with a redacted outcome. Manual processing attempts one due job. Request-triggered processing runs due work when a valid form submission reaches the site. Queue retries can run late on idle sites. Temporary failures use the configured interval and attempt limit. A configured live fallback is eligible only after a confirmed failure. Review uncertain jobs with your provider before sending another copy.

On hosts that support scheduled commands, set the execution method to **Cron** and run:

```sh
php /absolute/path/to/site/forms.php cron /absolute/document/root --allow-live
```

For a supervised worker, select **Background worker** and replace `cron` with `worker`. The command checks at most five jobs per pass. The worker waits five seconds before its next pass. Omit `--allow-live` in local or staging commands. Existing Capture jobs stay captured even when live processing is enabled. Mail shows the configured processing method and last run.

The queue and credentials live in owner-only files in the private form directory. Rotate credentials by editing the connection and supplying new values. Mail history has a 500-job limit. Completed history is pruned as mail is queued according to the site's retention setting. **Clear captured messages** removes the test copies. **Clear finished history** removes accepted, failed, disabled and cancelled jobs. Deleting a submission removes its inbox record. Captured messages and delivery history have their own retention. Host backups of the entire private directory include credentials and message content, so restrict access to those backups.

### Choose storage and back up a form inbox

**Form inbox → Download backup** exports submissions and read state as a portable NDJSON file. Keep it private. It contains submitted answers. The backup excludes mail settings, credentials, and queue history.

A fresh deployment uses private files by default. To use SQLite, enable PDO SQLite in both the receiver and application PHP environments, then select **Use SQLite** in Form inbox before opening the site to submissions.

Before moving a site or changing hosts, download its inbox backup. Deploy to the new folder, open it in Form inbox, and use **Restore backup**. Restore merges by submission ID and keeps existing records for duplicates. Check the resulting count and read state before retiring the old site. The upload is subject to the host's PHP limits. For a large inbox, ask the host to raise those limits. Recreate mail connections privately on the destination. To retain pending jobs and mail history on the same host, ask the host administrator to make a protected copy of the original private directory while receipt and queue processing are stopped. Check the new environment's mode and sender bindings before resuming processing.

## Host requirements and troubleshooting

- PHP needs sessions, JSON and Fileinfo. Enable ZIP, Phar and zlib for archive support and GD for resized thumbnails. Use a private PHP account and local storage with working file locks, hard links and atomic rename.
- If you see **HTTPS required**, ask the host to pass the trusted HTTPS flag to PHP. If you see **Sign-in is disabled**, check the PHP error log. PHP must be able to create and write a private directory above the web root. Ask the provider to permit this if its filesystem restrictions block access. Do not put the setup code under the web root.
- The private state base is in the parent of the site's document root. For a site nested under `public_html`, `htdocs` or `httpdocs`, state lives above that outer website directory. Use `FILEMAGICIAN_ROOT` and `FILEMAGICIAN_STATE` for custom absolute paths on the same filesystem.
- Existing environment credentials still work. Supplying either `FILEMAGICIAN_EMAIL` or `FILEMAGICIAN_PASSWORD_HASH` disables browser setup. Both must be valid to sign in that way. Remove both settings if you want to use the private account file.
- Use `index.php` as the directory index and open the folder URL. The included `.htaccess` enables clean paths such as `login` and `api/files/node` on Apache when `mod_rewrite` and per-directory overrides are enabled. Otherwise the application automatically uses query routes such as `?route=login`; no rewrite setup is required. Existing query links work in either mode. Hosts may hide dotfiles in their file manager, so check that `.htaccess` was extracted. The application rejects explicit script URLs. Disable directory listings and public error display. Use the complete ZIP. The generated `index.php` serves the application and the browser loads styles, scripts, images and editor workers from `assets/`.
- Packaged styles, scripts, editor workers and branding use URLs under `assets/<build-id>/`. The `.htaccess` inside that versioned directory enables long-lived caching on Apache when `mod_headers` and per-directory `FileInfo` overrides are available. On other hosts, apply long-lived caching only to those versioned static files. Signed-in pages, file downloads, and API responses use `no-store`.
- The application removes `X-Powered-By` from its responses. Ask the provider to disable `expose_php` and remove version banners on proxy responses and server error pages as well.
- Five failed sign-ins in five minutes temporarily block the account. Standard sessions expire after one hour of inactivity or eight hours total. Selecting **Remember me** enables a 24-hour persistent session, subject to the host’s PHP session retention. Use this option on a trusted device. Use the host's access controls and request limits for additional protection.
- For an internet-facing deployment, prefer a dedicated HTTPS hostname for fileMagician. Pages on the same origin share browser access, even when they live in separate subfolders.
- Check the host's PHP upload, POST, memory and execution limits. The default application budget is 1 GiB including recovery history and 10,000 entries. Monitor disk space. The host can change the byte budget through `FILEMAGICIAN_QUOTA_BYTES`.

## Optional Database workspace

For a new connection, you can fill in the fields manually or paste a `mysql://user:password@host:port/database` or `mariadb://user@host/database` URL and choose **Fill fields**. Review the fields before saving. The port defaults to `3306`, and accounts without a password can leave it blank. URL credentials can use percent encoding for reserved characters. The importer accepts the connection details in the URL authority and path.

Enable PHP's `pdo_mysql` and `sodium` extensions. Open **Database → Add connection**, enter the database details from your hosting panel, then choose **Test connection** or **Save connection**. Use an account with `SELECT` access limited to the application database. The host defaults to `localhost` and the port to `3306`. Remote database connections require TLS with a certificate trusted by the PHP server.

Use the sidebar picker to switch connections. The table list and search apply to the selected connection. Open the **Connection actions** menu to pin a connection or to edit, test, or delete a saved connection.

Saved profiles are encrypted in `database-connections.enc` in your private fileMagician state directory. Keep it and `database-connections.key` together in private backups. The state directory must be outside the managed workspace and web root. In the **Connections** sidebar, use **+** to add a profile or expand one to pin, edit, test or delete it. Pins are stored in the current browser. In the edit form, leave the password blank to retain it. Changes to the host, port or username require a password. Deleting a connection removes the saved profile from fileMagician.

Existing `FILEMAGICIAN_DATABASES` profiles still appear in the sidebar and are managed through server configuration. Server-managed profiles can set `sslCa` to an absolute path for private CAs.

Browsing uses read-only transactions and serves 25 rows per page. **Find on this page** searches the displayed results, while **Filters** applies up to five column filters across the table. Switch to **Columns** to inspect types, nullability and keys. Long text previews are capped at 256 characters and binary values are shown by byte size. Tables without a primary key, or tables modified between requests, may have rows shift between pages.

Row actions in the Data grid use the database account's `INSERT`, `UPDATE`, or `DELETE` privileges on the active application table. Row editing supports InnoDB, MyISAM, and Aria. Select a row by its number, then choose **Edit**, **Duplicate**, or **Delete**. These actions require a supported primary key, including composite keys. **Insert** is also available on tables without one. Auto-increment and generated columns are managed by the database. Binary data can be retained or duplicated with the row, while ordinary values, `NULL`, and defaults can be set in the form.

Table tabs show the SQL editor above the results. Use **Editor** to collapse it or **Table rows** to return to the paginated preview after running SQL. The plus button opens a standalone query tab. Table and query tabs keep their SQL drafts, results, and query history for the current page session. Open **History** from the titlebar and drag the top edge or use the arrow keys on the resize handle.

Separate SQL statements with semicolons. The editor sends them in order and shows each result in its own tab. Use **Stop after current** to skip queued statements. Each `SELECT` supports a single base table, column lists, `WHERE` comparisons joined by `AND`, `ORDER BY`, and `LIMIT` up to 100. The editor configures a 30-minute statement budget for MariaDB and for read-only SELECTs on MySQL. PHP-FPM, the web server or proxy, and the hosting provider may enforce shorter request limits.

The editor previews single-table `INSERT INTO … VALUES`, `UPDATE … SET … WHERE`, and `DELETE FROM … WHERE` on InnoDB. Use literal values and a column list for INSERT. UPDATE and DELETE require a supported primary key and a WHERE clause. Each preview covers up to 250 rows in the target table.

Select **Review transaction** to inspect all writes from that SQL run together. **Apply transaction** rechecks the reviewed rows, applies the writes in order, and commits once. If validation or any write fails, InnoDB changes roll back together. UPDATE and DELETE only affect the rows matched in their previews, so a later statement cannot target rows first inserted by the same transaction. Trigger side effects on nontransactional tables follow the database engine's rollback rules.

Use **Objects** to inspect the selected database’s triggers, events, and procedures. Triggers run through changes to their target tables, and cursor declarations appear in their procedures. Run an existing procedure with IN parameters using **Execute procedure**. Use the event’s definer account to enable, disable, or reschedule it. Open a supported event body in the SQL editor for immediate review and execution under the current database account. Object actions run separately from SQL write transactions and require the database account’s privileges.

Select **Edit SQL** to change the body of a trigger, event, or procedure while retaining its existing signature and settings. **Review changes** shows the current and proposed definitions side by side. Apply event changes directly on MySQL and MariaDB, and apply trigger and procedure body changes directly on MariaDB 10.6.1 or later using the definer account. On MySQL, copy the reviewed trigger or procedure replacement SQL and the current definition for a planned replacement.

Use **Schema** in the Database toolbar to open a read-only ER diagram. Select a connection, search tables or columns, and open a table by clicking its name. Foreign-key lines represent constraints within the configured database. Large diagrams show up to 120 tables and report when metadata is truncated.

In a table’s **Structure** view, open **Stage schema changes**. Add nullable columns, rename or drop columns, and add, rename, or drop indexes. Composite indexes use the selected column order. Review the generated `ALTER TABLE` with **Preview SQL**, then choose **Apply changes**. Apply requires the database account’s DDL privileges. A schema change detected after preview requires a fresh review. Dropping a column permanently deletes its values. Schema editing supports InnoDB, MyISAM, and Aria on MySQL 8.0+ or MariaDB 10.5.2+.

Open **Structure** on a table or **Details** on an ER diagram card to inspect columns, defaults, indexes, foreign keys, and the table definition when available. Structure links use `view=columns`, and a diagram's open inspector uses `view=schema&entity=table_name`.

Database links restore the selected connection, table, view, page, and sort, for example `/database?db=shop&table=orders&page=2`. Row action links such as `/database?db=shop&table=orders&action=edit&id=23` open the form. Mutations run only when the form is submitted. A row changed since the form opened must be reopened before it can be saved or deleted. Use browser Back and Forward to revisit views. Credentials, SQL drafts, query results, and filter values stay out of the address bar. Opening a query link in a fresh page opens the editor without running SQL.

## Optional activity storage

Enable `pdo_sqlite` for the PHP version serving this site. On first use, fileMagician creates `state/database.sqlite` outside the web root with the current schema. The same private directory holds the account, sign-in throttle and recovery files in either mode. Keep these files together. Changing modes requires signing in again.

The database holds relative paths, request times, operations, result codes, IP addresses, hashed session IDs and browser User-Agent descriptions, bookmarks, recent files, editor preferences and an index of recovery records. The activity log excludes submitted file contents, passwords, session cookies and CSRF tokens. It covers application events and selected errors. PHP diagnostics still go to the host error log.

The default event retention period is 30 days. Choose 1–365 days under **Server → Storage & account**. Shortening retention prunes older events immediately. Routine cleanup runs on sign-in and periodically during logging, keeping roughly 50,000 events at most. The log limit does not remove versions or trash. Database and backup sizes are separate from the workspace quota.

Set `FILEMAGICIAN_SQLITE=0` to disable the module. If the extension is missing or the database cannot be opened, the app automatically uses file-only mode. Open **Server → History** to search retained versions and trash, compare text, restore items or purge stored copies directly from private storage. Recent files and bookmarks are stored in the current browser and are removed when its site data is cleared. They do not sync to SQLite or other browsers. Fix any storage errors before enabling SQLite again. Existing database files remain private. On the next history lookup the index catches up with saves and deletions made in file-only mode. Activity events are not reconstructed for that interval.

To check the database or create a private SQLite snapshot, use the same path settings as [CLI recovery](#optional-command-line-recovery).

```sh
php index.php check
php index.php backup
```

The backup command prints the snapshot path. Copy it off the host and protect it like the rest of the private state. This snapshot covers SQLite data only. Back up the entire private directory with application writes paused to preserve the files, recovery copies and account together.

## Backup and upgrade

**Explorer → Backup & verify** downloads workspace files as a ZIP. **Test restore** extracts a downloaded ZIP into a temporary private folder, checks file contents against the archive, and removes the test copy. It leaves live files alone. The ZIP excludes application state, database contents, protected application files, Git metadata, and symbolic links. Continue backing up the private state separately.

Back up the entire private folder before an upgrade. Keep separate backups off the hosting account. To upgrade, replace the application files in a clean directory at the **same absolute path**. Leave the private folder in place. Remove the old application from the site before extracting the new ZIP so obsolete scripts and the old `src/` and `lib/` directories cannot remain accessible. If a returning installation asks you to create an account, stop and verify the original path and storage permissions first.

For a previous release with a `public/` document root, keep the old installation and its `storage/` directory outside the site while migrating. Reuse its private workspace and state through the path settings above. Preserving the resolved workspace path keeps the old recovery history available.

## Optional command-line recovery

Installation and sign-in do not require shell access. The compiled entry point also provides recovery in CLI mode. Run these commands from the extracted application directory. Set `FILEMAGICIAN_ROOT` to the same managed directory used in the browser and `FILEMAGICIAN_STATE` to the installation's private `state/` directory.

```sh
php index.php
php index.php restore RECORD_ID
```

A restore consumes the record. The parent folder must exist and the destination must be free. Move the current version aside before restoring an older version.
