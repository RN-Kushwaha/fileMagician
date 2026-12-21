# Install fileMagician on shared hosting

You need an HTTPS site, PHP 8.4.1 or newer in the 8.x series, and a hosting file manager that can open the folder above the website directory. The ZIP includes the built assets. There is no terminal command, database, separate installer or environment file to configure on the host.

## First launch

1. In your hosting panel, select the PHP version and enable HTTPS. Create an empty subfolder such as `public_html/filemagician/` within the site you want to manage.
2. Upload **fileMagician.zip** there, extract it and remove the uploaded ZIP. Check that `index.php`, `.htaccess`, `favicon.ico`, `assets/`, `LICENSE.txt` and `THIRD-PARTY-LICENSES.txt` are together. Keep all subfolders under `assets/` intact. If your panel adds a containing folder, use its URL.
3. Open the folder in your browser, for example `https://example.com/filemagician/`. The sign-in page will show **Create your account** and the location of a private setup code.
4. In the hosting file manager go up one level from `public_html`. Open the folder named on the page, then `state/setup-code.txt`. Copy the code into the form. Keep **Site document root** or choose **Site subfolder**, click **Browse folders**, and select **Use this folder** once you reach the right directory. Enter your email and a unique password twice, then select **Create account**.
5. Sign in. The Explorer lists your site's existing files. Create and download a small test file to verify that PHP can write to the site, then remove it.

The code proves access to the hosting account. It expires after 30 minutes. Reload the sign-in page to generate a fresh code after expiry. Creating the account removes the code and disables setup. The app stores only the email and password hash in `state/account.json`. Share neither the code nor the private account file.

## Optional hosting links

Sign in and open **… → Connect hosting tools**. Enter the normal login URLs for the hosting provider's database tool and terminal, then save. These optional links are stored in this browser. Use another trusted service for each destination and leave out credentials and session parameters. The ZIP includes a restricted file prompt and no server shell or embedded Adminer installation. No terminal is needed to deploy or set up the application.

## Optional system terminal

The shared-hosting release keeps **System** disabled by default. To enable it there, use an existing web terminal with its own authentication and access controls. A saved hosting link only opens a new tab.

1. Choose a trusted provider that explicitly permits embedding by your fileMagician site. Use a separate hostname and a restricted account. Configure the provider's working directory and tools independently. To edit the same files, it must have access to the same workspace. Keep the private state folder and application credentials out of that account's reach.
2. Set `FILEMAGICIAN_TERMINAL_URL` in the PHP host environment, for example `https://terminal.example.com/session/`. Use a lowercase hostname, optional port and simple path. Omit credentials, session IDs, query strings and fragments. Apply the setting and reload fileMagician. Remove the variable to disable the panel for subsequent page loads.
3. Select **Terminal → System**. The provider loads only when selected. Sign in and check the current directory with `pwd`. Changes made by the provider bypass fileMagician's history, locks and quota checks. Save pending edits first and refresh the explorer after external changes.
4. Sign out of the provider separately. Closing the panel or signing out of fileMagician does not guarantee that remote processes or the provider session end.

The source checkout has a built-in local shell under `make dev`. See [the local setup](README.md#system-terminal). To use an external provider in development, start with `FILEMAGICIAN_DEV_TERMINAL=0` and set `FILEMAGICIAN_TERMINAL_URL`. Local HTTP providers require distinct `localhost` and `127.0.0.1` hostnames.

If the provider blocks embedding, needs a different sign-in origin or requires cookies the browser blocks inside a frame, use **Open separately**. Keep the provider's protections in place. If the host offers no environment settings, use **… → Connect hosting tools** for a standalone link.

## Recover a password

Choose **Forgot password?** and locate the private recovery file shown on the page. Copy the first line into the form and enter a new password. The code expires after 30 minutes and is consumed by a successful reset. Existing sessions expire when the credentials change. If the account is configured in the environment, use the hosting settings to replace the password hash.

## Where files live

For an installation under `public_html`, the default layout looks like this. The suffix is specific to the installation path.

```text
account home/
├── public_html/                  managed website files
│   └── filemagician/             extracted application
└── filemagician-<suffix>/state/  private account, locks, login limits and recovery history
```

Fresh installs manage the document root of the site that serves the app. An addon domain uses its own document root. The app folder is excluded from workspace operations. If you install directly at a document root, the release's entry point and bundled files are excluded. Uploads and saves update live files, and your site's normal web-server rules apply to them. Keep independent backups.

Existing installs retain their current folder until you use **Settings → Workspace**. Select **Site document root** or use **Browse folders** to select an existing, PHP-writable subfolder, then choose **Save and switch**. The app saves the choice in private state and opens the selected workspace. Files and recovery history stay where they are. Reload other open fileMagician tabs before making changes.

`workspace.txt` was the older hosting-panel configuration method. The app reads existing copies until a workspace is saved through Settings. An explicit `FILEMAGICIAN_ROOT` in the PHP environment takes precedence and makes the Settings control read-only. Use that environment option to manage a directory outside the site. Keep state outside the managed folder and all web roots, on the same filesystem as the managed directory.

## Host requirements and troubleshooting

- PHP needs sessions, JSON and Fileinfo. Enable ZIP, Phar and zlib for archive support and GD for resized thumbnails. Use a private PHP account and local storage with working file locks, hard links and atomic rename.
- If you see **HTTPS required**, ask the host to pass the trusted HTTPS flag to PHP. If you see **Sign-in is disabled**, check the PHP error log. PHP must be able to create and write a private directory above the web root. Ask the provider to permit this if its filesystem restrictions block access. Do not put the setup code under the web root.
- The private state base is in the parent of the site's document root. For a site nested under `public_html`, `htdocs` or `httpdocs`, state lives above that outer website directory. Use `FILEMAGICIAN_ROOT` and `FILEMAGICIAN_STATE` for custom absolute paths on the same filesystem.
- Existing environment credentials still work. Supplying either `FILEMAGICIAN_EMAIL` or `FILEMAGICIAN_PASSWORD_HASH` disables browser setup. Both must be valid to sign in that way. Remove both settings if you want to use the private account file.
- Use `index.php` as the directory index and open the folder URL. The included `.htaccess` enables clean paths such as `login` and `api/files/node` on Apache when `mod_rewrite` and per-directory overrides are enabled. Otherwise the application automatically uses query routes such as `?route=login`; no rewrite setup is required. Existing query links work in either mode. Hosts may hide dotfiles in their file manager, so check that `.htaccess` was extracted. The application rejects explicit script URLs. Disable directory listings and public error display. Use the complete ZIP. The generated `index.php` serves the application and the browser loads styles, scripts, images and editor workers from `assets/`.
- Packaged styles, scripts, editor workers and branding use URLs under `assets/<build-id>/`. The `.htaccess` inside that versioned directory enables long-lived caching on Apache when `mod_headers` and per-directory `FileInfo` overrides are available. On other hosts, apply long-lived caching only to those versioned static files. Signed-in pages, file downloads, and API responses use `no-store`.
- The application removes `X-Powered-By` from its responses. Ask the provider to disable `expose_php` and remove version banners on proxy responses and server error pages as well.
- Five failed sign-ins in five minutes temporarily block the account. Sessions expire after 15 minutes of inactivity or eight hours total. Selecting **Remember me** enables a 24-hour persistent session, subject to the host’s PHP session retention. Use this option on a trusted device. Use the host's access controls and request limits for additional protection.
- Check the host's PHP upload, POST, memory and execution limits. The default application budget is 1 GiB including recovery history and 10,000 entries. Monitor disk space. The host can change the byte budget through `FILEMAGICIAN_QUOTA_BYTES`.

## Optional Database workspace

For a new connection, you can fill in the fields manually or paste a `mysql://user:password@host:port/database` or `mariadb://user@host/database` URL and choose **Fill fields**. Review the fields before saving. The port defaults to `3306`, and accounts without a password can leave it blank. URL credentials can use percent encoding for reserved characters. The importer accepts the connection details in the URL authority and path.

Enable PHP's `pdo_mysql` and `sodium` extensions. Open **Database → Add connection**, enter the database details from your hosting panel, then choose **Test connection** or **Save connection**. Use an account with `SELECT` access limited to the application database. The host defaults to `localhost` and the port to `3306`. Remote database connections require TLS with a certificate trusted by the PHP server.

Use the sidebar picker to switch connections. The table list and search apply to the selected connection. Open the **Connection actions** menu to pin a connection or to edit, test, or delete a saved connection.

Saved profiles are encrypted in `database-connections.enc` in your private fileMagician state directory. Keep it and `database-connections.key` together in private backups. The state directory must be outside the managed workspace and web root. In the **Connections** sidebar, use **+** to add a profile or expand one to pin, edit, test or delete it. Pins are stored in the current browser. In the edit form, leave the password blank to retain it. Changes to the host, port or username require a password. Deleting a connection removes the saved profile from fileMagician.

Existing `FILEMAGICIAN_DATABASES` profiles still appear in the sidebar and are managed through server configuration. Server-managed profiles can set `sslCa` to an absolute path for private CAs.

Browsing uses read-only transactions and serves 25 rows per page. **Find on this page** searches the displayed results, while **Filters** applies up to five column filters across the table. Switch to **Columns** to inspect types, nullability and keys. Long text previews are capped at 256 characters and binary values are shown by byte size. Tables without a primary key, or tables modified between requests, may have rows shift between pages.

Row actions in the Data grid use the database account's `INSERT`, `UPDATE`, or `DELETE` privileges on the active application table. Row editing supports InnoDB, MyISAM, and Aria. Select a row by its number, then choose **Edit**, **Duplicate**, or **Delete**. These actions require a supported primary key, including composite keys. **Insert** is also available on tables without one. Auto-increment and generated columns are managed by the database. Binary data can be retained or duplicated with the row, while ordinary values, `NULL`, and defaults can be set in the form.

Table tabs show the SQL editor above the results. Use **Editor** to collapse it or **Table rows** to return to the paginated preview after running SQL. The plus button opens a standalone query tab. Table and query tabs keep their SQL drafts, results, and query history for the current page session. Open **History** from the titlebar and drag the top edge or use the arrow keys on the resize handle. The editor accepts one read-only `SELECT` from a base table in the selected connection. It supports column lists, `WHERE` comparisons joined by `AND`, `ORDER BY`, and `LIMIT` up to 100.

Use **Schema** in the Database toolbar to open a read-only ER diagram. Select a connection, search tables or columns, and open a table by clicking its name. Foreign-key lines represent constraints within the configured database. Large diagrams show up to 120 tables and report when metadata is truncated.

In a table’s **Structure** view, open **Stage schema changes**. Add nullable columns, rename or drop columns, and add, rename, or drop indexes. Composite indexes use the selected column order. Review the generated `ALTER TABLE` with **Preview SQL**, then choose **Apply changes**. Apply requires the database account’s DDL privileges. A schema change detected after preview requires a fresh review. Dropping a column permanently deletes its values. Schema editing supports InnoDB, MyISAM, and Aria on MySQL 8.0+ or MariaDB 10.5.2+.

Open **Structure** on a table or **Details** on an ER diagram card to inspect columns, defaults, indexes, foreign keys, and the table definition when available. Structure links use `view=columns`, and a diagram's open inspector uses `view=schema&entity=table_name`.

Database links restore the selected connection, table, view, page, and sort, for example `/database?db=shop&table=orders&page=2`. Row action links such as `/database?db=shop&table=orders&action=edit&id=23` open the form. Mutations run only when the form is submitted. A row changed since the form opened must be reopened before it can be saved or deleted. Use browser Back and Forward to revisit views. Credentials, SQL drafts, query results, and filter values stay out of the address bar. Opening a query link in a fresh page opens the editor without running SQL.

## Optional activity storage

Enable `pdo_sqlite` for the PHP version serving this site. On first use, fileMagician creates `state/database.sqlite` outside the web root with the current schema. The same private directory holds the account, sign-in throttle and recovery files in either mode. Keep these files together. Changing modes requires signing in again.

The database holds relative paths, request times, operations, result codes, IP addresses, session fingerprints and browser descriptions, bookmarks, recent files, editor preferences and an index of recovery records. The activity log excludes submitted file contents, passwords, session cookies and CSRF tokens. It covers application events and selected errors. PHP diagnostics still go to the host error log.

The default event retention period is 30 days. Choose 1–365 days under **Server → Storage & account**. Shortening retention prunes older events immediately. Routine cleanup runs on sign-in and periodically during logging, keeping roughly 50,000 events at most. The log limit does not remove versions or trash. Database and backup sizes are separate from the workspace quota.

Set `FILEMAGICIAN_SQLITE=0` to disable the module. If the extension is missing or the database cannot be opened, the app automatically uses file-only mode. Open **Server → History** to search retained versions and trash, compare text, restore items or purge stored copies directly from private storage. Recent files and bookmarks are stored in the current browser and are removed when its site data is cleared. They do not sync to SQLite or other browsers. Fix any storage errors before enabling SQLite again. Existing database files remain private. On the next history lookup the index catches up with saves and deletions made in file-only mode. Activity events are not reconstructed for that interval.

To check the database or create a private SQLite snapshot, use the same path settings as [CLI recovery](#optional-command-line-recovery).

```sh
php index.php check
php index.php backup
```

The backup command prints the snapshot path. Copy it off the host and protect it like the rest of the private state. This snapshot covers SQLite data only. Back up the entire private directory with application writes paused to preserve the files, recovery copies and account together.

## Backup and upgrade

Back up the entire private folder before an upgrade. Keep separate backups off the hosting account. To upgrade, replace the application files in a clean directory at the **same absolute path**. Leave the private folder in place. Remove the old application from the site before extracting the new ZIP so obsolete scripts and the old `src/` and `lib/` directories cannot remain accessible. If a returning installation asks you to create an account, stop and verify the original path and storage permissions first.

For a previous release with a `public/` document root, keep the old installation and its `storage/` directory outside the site while migrating. Reuse its private workspace and state through the path settings above. Preserving the resolved workspace path keeps the old recovery history available.

## Optional command-line recovery

Installation and sign-in do not require shell access. The compiled entry point also provides recovery in CLI mode. Run these commands from the extracted application directory. Set `FILEMAGICIAN_ROOT` to the same managed directory used in the browser and `FILEMAGICIAN_STATE` to the installation's private `state/` directory.

```sh
php index.php
php index.php restore RECORD_ID
```

A restore consumes the record. The parent folder must exist and the destination must be free. Move the current version aside before restoring an older version.
