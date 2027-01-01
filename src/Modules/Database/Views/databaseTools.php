<?php
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<dialog id="dbTools" class="drawer dbDrawer" aria-labelledby="dbToolsTitle">
    <header>
        <h2 id="dbToolsTitle"></h2>
        <button type="button" class="iconButton" aria-label="Close" data-dismiss><i data-lucide="x"></i></button>
    </header>
    <div class="databaseDrawerBody dbDetails">
        <p id="dbToolsSource" class="dbStatus"></p>
        <div id="dbToolsFields">
            <section id="dbTableDesign">
                <div class="dbRule">
                    <label>Design<select id="dbDefinitionMode">
                        <option value="create">Create table</option>
                        <option value="alter">Manage constraints</option>
                    </select></label>
                    <label>Table name<input id="dbDefinitionName" maxlength="63" placeholder="orders" autocomplete="off"></label>
                    <label>Existing table<select id="dbDefinitionTable"></select></label>
                </div>
                <p id="dbDefinitionHint" class="dbStatus"></p>
                <details open id="dbDefinitionFields">
                    <summary>Columns &amp; primary key</summary>
                    <div id="dbDefinitionColumns"></div>
                    <button type="button" class="compactButton" id="dbAddColumn">Add column</button>
                </details>
                <details open>
                    <summary>Constraints</summary>
                    <div id="dbExistingKeys"></div>
                    <div id="dbConstraints"></div>
                    <div class="databaseSchemaActions">
                        <button type="button" class="compactButton" id="dbAddUnique">Unique key</button>
                        <button type="button" class="compactButton" id="dbAddForeign">Foreign key</button>
                        <button type="button" class="compactButton" id="dbAddCheck">Check</button>
                    </div>
                </details>
            </section>
            <section id="dbDataTransfer">
                <div class="dbRule">
                    <label>Action<select id="dbTransferMode">
                        <option value="export" data-help="One object per row. Binary values use base64. Generated columns are omitted." data-csv="CSV includes headings. Formula-like text starts with an apostrophe. NULL is written as \N. Use JSON Lines for binary values.">Export table</option>
                        <option value="backup" data-help="Save selected tables and portable schema metadata in a .fmbackup file. Views, triggers, routines, grants, custom defaults and specialized constraints need native backups. Store this unencrypted file securely.">Back up data</option>
                        <option value="import" data-help="Use one JSON object per line with matching fields. Rows are appended in one transaction. Constraints and triggers run on apply." data-csv="Use column names in the first row. Rows are appended in one transaction. Constraints and triggers run on apply.">Import rows</option>
                        <option value="restore" data-help="Restore into empty matching tables. Existing rows block the restore. Uploaded SQL never runs. Database triggers still run.">Restore data</option>
                        <option value="fresh" data-help="Verify rows and column collations in an empty destination. Check other schema details separately. MySQL and MariaDB may leave empty tables after failure.">Recover into empty database</option>
                        <option value="native" data-help="Export the configured schema with the native dump tool. Back up roles separately. Pause schema changes and writes to nontransactional tables. Restore only into an isolated database with native tools." data-sqlite="Download a consistent SQLite file after integrity and reference checks. Store securely and test a separate copy.">Native backup</option>
                        <option value="snapshot" data-help="Use a trusted standalone snapshot with all WAL changes checkpointed. Check its digest against your backup. Restore creates a new workspace file and never replaces existing files.">Restore SQLite snapshot</option>
                    </select></label>
                    <label>Table<select id="dbTransferTable"></select></label>
                    <label>Format<select id="dbTransferFormat">
                        <option value="csv">CSV</option>
                        <option value="jsonl">JSON Lines</option>
                    </select></label>
                    <label>Separator<select id="dbSeparator">
                        <option value=",">Comma</option>
                        <option value=";">Semicolon</option>
                        <option value="tab">Tab</option>
                    </select></label>
                    <label>Use NULL marker<input type="checkbox" id="dbNulls"></label>
                </div>
                <details id="dbExportFilter" hidden>
                    <summary>Filter exported rows</summary>
                    <div class="dbRule">
                        <label>Column<input type="text" maxlength="128" id="dbExportColumn" placeholder="All rows"></label>
                        <label>Comparison<select id="dbExportOperator"><option value="equals">Equals</option><option value="contains">Contains</option><option value="null">Is NULL</option><option value="not-null">Is not NULL</option></select></label>
                        <label>Value<input id="dbExportValue" maxlength="1024"></label>
                    </div>
                </details>
                <details id="dbImportOptions" hidden>
                    <summary>Column mapping and duplicates</summary>
                    <div class="dbRule">
                        <label>Existing primary keys<select id="dbDuplicates"><option value="reject">Reject batch</option><option value="skip">Skip matches · 10,000 max</option></select></label>
                        <label><input id="dbPrecise" type="checkbox"> Identify failed row (slower)</label>
                        <label>CSV encoding<select id="dbEncoding"><option>UTF-8</option><option>Windows-1252</option><option>ISO-8859-1</option></select></label>
                        <label>NULL marker<input id="dbNullMarker" value="\N" maxlength="128"></label>
                    </div>
                    <div id="dbMappings"></div>
                    <button class="compactButton" type="button" id="dbMapColumn">Map CSV column</button>
                    <p class="dbStatus">Unmapped headings keep their names. Existing values are never replaced. Check the sample before applying.</p>
                </details>
                <div class="dbRule" id="dbSnapshot" hidden><label>New database path<input id="dbSnapshotPath" placeholder="restored.sqlite" autocomplete="off"></label></div>
                <p id="dbTransferHelp" class="dbStatus"></p>
                <div class="dbStatus" id="dbBackupInfo" role="status" hidden></div>
                <details open id="dbBackupTables">
                    <summary>Include tables · <span id="dbBackupCount"></span></summary>
                    <div class="dbRule">
                        <label>Filter tables<input id="dbBackupFilter" type="search"></label>
                        <button type="button" class="compactButton" id="dbBackupAll">Select visible</button>
                        <button type="button" class="compactButton" id="dbBackupNone">Clear</button>
                    </div>
                    <div class="toolbar" id="dbBackupList"></div>
                </details>
                <div class="dbRule"><label>Source file<input type="file" id="dbTransferFile"></label></div>
                <p class="dbStatus">CSV and JSON Lines up to 4 GiB or 20 million rows. Backups up to 512 MiB or 2 million rows. Each record up to 4 MiB.</p>
            </section>
        </div>
        <div class="dbRule" id="dbResumeUpload" hidden>
            <span>Paused upload · Select the same file to resume within an hour.</span>
            <button class="compactButton" id="dbDiscardUpload" type="button">Discard upload</button>
        </div>
        <progress id="dbUploadProgress" aria-label="Uploading file" hidden></progress>
        <section id="dbToolReview" hidden>
            <div class="toolbar">
                <strong>Review</strong>
                <button type="button" class="compactButton" id="dbCopyDefinition">Copy SQL</button>
            </div>
            <div id="dbToolSummary"></div>
            <pre id="dbToolPreview" tabindex="0"></pre>
        </section>
    </div>
    <footer class="toolbar">
        <span role="status" id="dbToolsStatus" class="dbStatus"></span>
        <div class="compactToolbar">
            <button type="button" class="compactButton" id="dbStopUpload" hidden>Pause upload</button>
            <button type="button" class="compactButton primary" id="dbToolReviewButton"></button>
            <button type="button" class="compactButton primary" id="dbToolApply" hidden></button>
        </div>
    </footer>
</dialog>
