<?php
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<div class="workspace databaseWorkspace" id="workspaceDatabase">
    <aside class="workspaceSidebar dbSidebar" id="dbSidebar" aria-label="Database">
        <h2 class="dbSidebarHeading">Connections</h2>
        <div class="dbConnectionBar toolbarControls" id="dbConnectionBar">
            <label class="databasePicker" hidden>
                <i data-lucide="database"></i>
                <select id="dbConnectionPicker" aria-label="Active database connection"></select>
            </label>
            <button class="iconButton" id="dbConnectionMenuButton" type="button" aria-label="Connection actions" title="Connection actions" popovertarget="dbConnectionMenu" hidden><i data-lucide="ellipsis"></i></button>
            <button class="iconButton" id="dbRefreshConnections" type="button" aria-label="Refresh connections" title="Refresh connections"><i data-lucide="refresh-cw"></i></button>
            <button class="iconButton" id="dbAddConnection" type="button" aria-haspopup="dialog" aria-label="Add connection" title="Add connection"><i data-lucide="plus"></i></button>
        </div>
        <div class="menu" id="dbConnectionMenu" popover aria-label="Connection actions">
            <button id="dbPinConnection" type="button"><i data-lucide="star"></i><span>Pin connection</span></button>
            <button id="dbEditConnection" type="button"><i data-lucide="pencil"></i> Edit connection</button>
            <button id="dbTestConnection" type="button"><i data-lucide="plug"></i> Test connection</button>
            <button id="dbDeleteConnection" class="danger" type="button"><i data-lucide="trash-2"></i> Delete connection</button>
        </div>
        <div class="dbTableHeader" id="dbTableHeader" hidden>
            <div><h3>Tables</h3><span id="dbTableCount" aria-live="polite"></span></div>
            <div class="compactToolbar">
                <button type="button" id="dbCreate" class="compactButton" title="Create table or add constraints" aria-haspopup="dialog"><i data-lucide="plus"></i>Table</button>
                <button type="button" id="dbTransfer" class="compactButton" title="Import, export, backup and restore" aria-haspopup="dialog"><i data-lucide="database"></i>Transfers</button>
            </div>
            <div class="compactToolbar">
                <button type="button" id="dbAdmin" class="compactButton" title="Activity, access and schema comparison" aria-haspopup="dialog"><i data-lucide="workflow"></i>Admin</button>
                <button type="button" id="dbLibrary" class="compactButton" title="Saved queries and dashboards" aria-haspopup="dialog"><i data-lucide="star"></i>Library</button>
            </div>
            <label class="dbSearch">
                <i data-lucide="search"></i>
                <input id="dbFindTable" type="search" aria-label="Search tables" placeholder="Filter tables…" autocomplete="off">
            </label>
        </div>
        <p id="dbConnectionsStatus" class="dbStatus" role="status"></p>
        <button class="compactButton" id="dbRetryTables" type="button" hidden><i data-lucide="refresh-cw"></i> Retry tables</button>
        <nav id="dbTableList" aria-label="Tables"></nav>
    </aside>
    <div class="resizeGrip sidebarGrip" role="separator" tabindex="0" aria-label="Resize sidebar" aria-orientation="vertical" aria-valuemin="180" aria-valuemax="800"></div>
    <main class="databaseMain" aria-labelledby="dbTitle">
        <?php require __DIR__ . '/toolbar.php'; ?>
        <div id="dbEmpty" class="dbEmpty">
            <i data-lucide="table-2"></i>
            <p class="dbStatus" id="dbEmptyStatus" role="status">Loading database connections…</p>
            <button class="compactButton primary" id="dbEmptyAdd" type="button" hidden>Add connection</button>
            <button class="compactButton" id="dbEmptyRetry" type="button" hidden>Retry</button>
        </div>
        <section class="dbContent" id="dbBrowse" role="tabpanel" aria-label="Table browser" hidden>
            <div id="dbTableQueryEditor"></div>
            <div class="dbContent" id="dbTableQueryResults" hidden></div>
            <div class="dbContent" id="dbTablePreview">
                <div class="dbResultsTools" id="dbResultsTools" hidden>
                    <label class="dbSearch"><i data-lucide="search"></i><input type="search" id="dbFindRow" placeholder="Find on this page…" aria-label="Find rows on this page"></label>
                    <button class="compactButton" title="Column filters" aria-label="Filters" id="dbFilterToggle" type="button" aria-expanded="false" aria-controls="dbFilterPanel" hidden><i data-lucide="list-filter"></i><span>Filters</span></button>
                    <div class="dbRowActions toolbarControls" id="dbRowActions" role="group" aria-label="Row actions" hidden>
                        <span id="dbSelectionCount" role="status"></span>
                        <button class="iconButton" id="dbInsertRow" type="button" title="Insert row" aria-label="Insert row"><i data-lucide="plus"></i></button>
                        <button class="iconButton" id="dbEditRow" type="button" title="Edit selected row" aria-label="Edit selected row" disabled><i data-lucide="pencil"></i></button>
                        <button class="iconButton" id="dbDuplicateRow" type="button" title="Duplicate selected row" aria-label="Duplicate selected row" disabled><i data-lucide="copy"></i></button>
                        <button class="iconButton" id="dbBulkEdit" type="button" title="Bulk edit selected rows" aria-label="Bulk edit selected rows" hidden disabled><i data-lucide="list-checks"></i></button>
                        <button class="iconButton danger" id="dbDeleteRow" type="button" title="Delete selected row" aria-label="Delete selected row" disabled><i data-lucide="trash-2"></i></button>
                    </div>
                </div>
                <div class="dbRowStatus">
                    <p id="dbStatus" class="dbStatus" role="status"></p>
                    <button class="compactButton" id="dbRetryRows" type="button" hidden><i data-lucide="refresh-cw"></i> Retry</button>
                </div>
                <div class="dbDraftBar" id="dbDraftBar" hidden>
                    <span id="dbDraftCount" role="status"></span>
                    <button type="button" id="dbDiscardDraft" class="compactButton">Discard</button>
                    <button type="button" id="dbSaveDraft" class="compactButton primary">Save changes</button>
                </div>
                <div class="dbGrid" id="dbGrid" role="region" aria-label="Table rows" tabindex="0" hidden></div>
                <div class="dbStructure" id="dbStructure" aria-label="Table structure" hidden>
                    <details class="dbSchemaEditor" id="dbSchemaEditor" hidden>
                        <summary>Stage schema changes <output id="dbSchemaCount"></output></summary>
                        <form id="dbSchemaStage" class="dbRule">
                            <label>Change
                                <select id="dbSchemaKind">
                                    <option value="addColumn">Add column</option>
                                    <option value="renameColumn">Rename column</option>
                                    <option value="dropColumn">Drop column</option>
                                    <option value="addIndex">Add index</option>
                                    <option value="renameIndex">Rename index</option>
                                    <option value="dropIndex">Drop index</option>
                                </select>
                            </label>
                            <label id="dbSchemaSourceField"><span>Column or index</span><select id="dbSchemaSource"></select></label>
                            <label id="dbSchemaNameField">Name<input id="dbSchemaName" maxlength="64" autocomplete="off"></label>
                            <label id="dbSchemaTypeField">Type<select id="dbSchemaType"></select></label>
                            <fieldset id="dbIndexColumns" hidden>
                                <legend>Index columns in order</legend>
                                <div><select id="dbIndexColumn" aria-label="Index column"></select>
                                    <button type="button" id="dbAddIndexColumn" class="compactButton">Add column</button></div>
                                <ol id="dbIndexColumnOrder"></ol>
                            </fieldset>
                            <button type="submit" class="compactButton" id="dbStageChange">Stage change</button>
                        </form>
                        <ol id="dbSchemaChanges"></ol>
                        <div class="databaseSchemaActions toolbarControls">
                            <button type="button" id="dbDiscardSchema" class="compactButton">Discard batch</button>
                            <button type="button" id="dbReviewSchema" class="compactButton">Preview SQL</button>
                        </div>
                        <div id="dbSchemaReview" hidden>
                            <pre id="dbSchemaSql" tabindex="0" aria-label="SQL preview"></pre>
                            <p id="dbSchemaWarning">Applying the batch changes the table immediately.</p>
                            <button type="button" id="dbApplySchema" class="compactButton primary">Apply changes</button>
                        </div>
                        <p id="dbSchemaStatus" class="dbStatus" role="status"></p>
                    </details>
                    <div id="dbStructureBody" class="dbInspectorLayout">
                        <div class="dbGrid" id="dbStructureColumns" role="region" aria-label="Column definitions" tabindex="0"></div>
                    </div>
                </div>
                <footer class="dbPager" id="dbPager" hidden>
                    <span id="dbRowCount" role="status"></span>
                    <span id="dbRowDuration"></span>
                    <nav id="dbPageNavigation" aria-label="Database pages">
                        <button class="iconButton" type="button" id="dbPrevious" title="Previous page" aria-label="Previous page"><i data-lucide="chevron-left"></i></button>
                        <span id="dbPage"></span>
                        <button class="iconButton" type="button" id="dbNext" title="Next page" aria-label="Next page"><i data-lucide="chevron-right"></i></button>
                    </nav>
                </footer>
            </div>
        </section>
        <section class="dbContent" id="dbQueryView" role="tabpanel" aria-label="Query editor" hidden>
            <form id="dbQueryForm">
                <div class="dbSql" id="dbSqlEditor" hidden></div>
                <textarea id="dbSql" class="dbSql" aria-label="SQL query" aria-describedby="dbQueryHint" spellcheck="false" autocapitalize="off" autocomplete="off" placeholder="SELECT * FROM table_name LIMIT 25;"></textarea>
                <div class="compactToolbar">
                    <button type="button" class="compactButton" id="dbDesign" aria-haspopup="dialog"><i data-lucide="workflow"></i>Build query</button>
                    <button type="button" class="compactButton" id="dbExplain" aria-haspopup="dialog" title="Explain one SELECT or the selected text"><i data-lucide="layers"></i>Explain</button>
                    <button type="button" class="compactButton" id="dbRunSelection" title="Run only the highlighted SQL (Ctrl/Command+Shift+Enter)" disabled>Run selection</button>
                    <button type="button" class="compactButton" id="dbFormat" title="Format selection or whole query">Format SQL</button>
                    <button type="button" class="compactButton" id="dbSuggest" title="Suggest SQL, tables and columns (Ctrl+Space)" hidden>Suggest</button>
                    <button type="button" class="compactButton" id="dbPlain" hidden>Plain text</button>
                    <button type="button" class="compactButton" id="dbBookmark" aria-haspopup="dialog">Save query</button>
                    <select id="dbSeconds" aria-label="Query timeout" title="Limit each SELECT. The profile limit always applies. Without one, the default is 30 seconds.">
                        <option value="">Profile or 30 seconds</option>
                        <option value="5">5 seconds</option>
                        <option value="30">30 seconds</option>
                        <option value="120">2 minutes</option>
                        <option value="300">5 minutes</option>
                        <option value="1800">30 minutes</option>
                    </select>
                    <p id="dbQueryHint" class="dbStatus"><?= \FileMagician\Core\Configuration\Projects::mode() === 'readonly'
                        ? 'Read-only · Separate SELECTs with semicolons.'
                        : 'Separate statements with semicolons. Writes open a preview.' ?></p>
                </div>
            </form>
            <div class="dbContent" id="dbQueryResults">
                <div id="dbQueryResultTabs" class="dbQueryResultTabs" role="tablist" aria-label="Query results" hidden></div>
                <div id="dbQueryProgress" class="dbQueryProgress" hidden>
                    <span id="dbQueryProgressText"></span>
                    <button type="button" id="dbCancelQuery" class="compactButton">Cancel query</button>
                    <button type="button" id="dbStopQueries" class="compactButton">Stop after current</button>
                </div>
                <div id="dbQueryBatchBar" class="dbQueryProgress" hidden>
                    <span id="dbQueryBatchStatus" role="status"></span>
                    <button type="button" id="dbReviewQueryBatch" class="compactButton primary">Review transaction</button>
                </div>
                <div class="dbContent" id="dbQueryResultPanel" role="group">
                    <div class="toolbar">
                        <p id="dbQueryStatus" class="dbStatus" role="status" hidden></p>
                        <div id="dbQueryPages" class="compactToolbar" hidden>
                            <button type="button" class="compactButton" id="dbPageBack">Previous rows</button>
                            <span class="dbStatus" id="dbPageLabel"></span>
                            <button type="button" class="compactButton" id="dbPageNext">Next rows</button>
                        </div>
                        <button type="button" id="dbExportAll" class="compactButton" aria-haspopup="dialog" hidden>Export all pages</button>
                        <div id="dbExport" class="compactToolbar" hidden>
                            <button type="button" id="dbChart" class="compactButton" aria-haspopup="dialog">Chart</button>
                            <button type="button" id="dbExplore" class="compactButton" aria-haspopup="dialog">Explore</button>
                            <button type="button" id="dbClearResultFilter" class="compactButton" hidden>Show all</button>
                            <button type="button" id="dbSaveCsv" class="compactButton" title="Download displayed rows as spreadsheet-safe CSV">CSV</button>
                            <button type="button" id="dbSaveJson" class="compactButton" title="Download displayed rows as JSON">JSON</button>
                            <button type="button" id="dbCopyJson" class="compactButton">Copy JSON</button>
                        </div>
                    </div>
                    <div id="dbQueryReview" class="dbQueryReview" hidden>
                        <code id="dbQueryReviewSql"></code>
                        <p class="dbStatus" id="dbQueryReviewHint"></p>
                        <div class="dbQueryReviewActions">
                            <button type="button" id="dbToggleProposed" class="compactButton" aria-pressed="false" hidden>Proposed values</button>
                        </div>
                    </div>
                    <div class="dbGrid" id="dbQueryGrid" role="region" aria-label="Query results" tabindex="0" hidden></div>
                </div>
            </div>
        </section>
        <section class="dbContent dbDiagram" id="dbDiagram" role="tabpanel" aria-label="ER schema diagram" hidden>
            <div class="dbDiagramToolbar">
                <select id="dbDiagramConnection" aria-label="Schema connection"></select>
                <label class="dbSearch">
                    <i data-lucide="search"></i><input id="dbDiagramSearch" type="search" aria-label="Find tables in diagram" placeholder="Find tables…">
                </label>
                <button type="button" id="dbModelEdit" class="compactButton" aria-haspopup="dialog">Model tables</button>
                <div class="databaseDiagramZoom toolbarControls" role="group" aria-label="Diagram zoom">
                    <button class="iconButton" id="dbDiagramZoomOut" type="button" title="Zoom out" aria-label="Zoom out"><i data-lucide="minus"></i></button>
                    <output id="dbDiagramScale">100%</output>
                    <button class="iconButton" id="dbDiagramZoomIn" type="button" title="Zoom in" aria-label="Zoom in"><i data-lucide="plus"></i></button>
                    <button class="iconButton" id="dbDiagramFit" type="button" title="Fit diagram" aria-label="Fit diagram"><i data-lucide="maximize"></i></button>
                    <button class="iconButton" id="dbDiagramRefresh" type="button" title="Refresh diagram" aria-label="Refresh diagram"><i data-lucide="refresh-cw"></i></button>
                </div>
            </div>
            <p class="dbStatus dbDiagramStatus" id="dbDiagramStatus" role="status"></p>
            <div id="dbDiagramBody" class="dbInspectorLayout">
                <div class="dbDiagramViewport" id="dbDiagramViewport" tabindex="0" aria-label="Scrollable relationship diagram">
                    <div id="dbDiagramExtent">
                        <div id="dbDiagramCanvas" class="dbDiagramCanvas"></div>
                    </div>
                </div>
            </div>
            <details class="dbDiagramRelationships" id="dbDiagramRelationships" hidden>
                <summary>Foreign keys <span id="dbDiagramKeyCount"></span></summary>
                <ul id="dbDiagramKeyList"></ul>
            </details>
        </section>
        <aside id="dbInspector" aria-labelledby="dbInspectorTitle" hidden>
            <header>
                <h3 id="dbInspectorTitle"></h3>
                <button class="iconButton" id="dbInspectRows" type="button" aria-label="Open table rows" title="Open table rows" hidden><i data-lucide="table-2"></i></button>
                <button class="iconButton" id="dbInspectRefresh" type="button" aria-label="Refresh table structure" title="Refresh table structure"><i data-lucide="refresh-cw"></i></button>
                <button class="iconButton" id="dbInspectClose" type="button" aria-label="Close table inspector" title="Close table inspector" hidden><i data-lucide="x"></i></button>
            </header>
            <p class="dbStatus" id="dbInspectStatus" role="status"></p>
            <div id="dbInspectDetails"></div>
        </aside>
        <section class="dbConsole" id="dbConsole" aria-labelledby="dbConsoleTitle" hidden>
            <div class="dbConsoleGrip" id="dbConsoleGrip" role="separator" aria-label="Resize query history"
                 aria-orientation="horizontal" aria-valuemin="80" aria-valuenow="160" aria-valuemax="400" tabindex="0"></div>
            <header>
                <h2 id="dbConsoleTitle">Query history <span id="dbConsoleCount">0</span></h2>
                <div class="databaseHeaderActions toolbarControls">
                    <button class="iconButton" type="button" id="dbConsoleClear" title="Clear query history" aria-label="Clear query history"><i data-lucide="trash-2"></i></button>
                    <button class="iconButton" type="button" id="dbConsoleClose" title="Close query history" aria-label="Close query history"><i data-lucide="x"></i></button>
                </div>
            </header>
            <div class="dbConsoleBody" id="dbConsoleBody" tabindex="0">
                <p id="dbConsoleEmpty" class="dbStatus">Query activity appears here.</p>
                <table id="dbConsoleLog" hidden>
                    <thead><tr><th scope="col">Time</th><th scope="col">Status</th><th scope="col">Query</th><th scope="col">Details</th><th scope="col">Reuse</th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
        </section>
    </main>
<?php require __DIR__ . '/queryTools.php'; ?>
<dialog id="dbQueryBatchDialog" class="drawer dbDrawer" aria-labelledby="dbQueryBatchTitle">
    <header>
        <h2 id="dbQueryBatchTitle">Review SQL transaction</h2>
        <button type="button" id="dbCloseQueryBatch" class="iconButton" title="Close review" aria-label="Close review"><i data-lucide="x"></i></button>
    </header>
    <div class="databaseDrawerBody">
        <p class="dbStatus">Statements run in order against the reviewed rows. The review reflects the data before any write in this transaction.</p>
        <p class="dbStatus">Changes to nontransactional tables made by triggers are outside the rollback.</p>
        <div id="dbQueryBatchEntries"></div>
    </div>
    <footer>
        <p class="dbStatus" id="dbQueryBatchFeedback" role="status"></p>
        <button type="button" id="dbApplyQueryBatch" class="compactButton primary">Apply transaction</button>
    </footer>
</dialog>
<dialog id="dbObjectsDialog" class="drawer dbDrawer" aria-labelledby="dbObjectsTitle">
    <header>
        <h2 id="dbObjectsTitle">Database objects</h2>
        <button type="button" id="dbObjectsClose" class="iconButton" title="Close objects" aria-label="Close objects"><i data-lucide="x"></i></button>
    </header>
    <div class="databaseDrawerBody">
        <label class="compactField">Object
            <select id="dbObjectPicker"></select>
        </label>
        <div id="dbObjectDetail" class="dbDetails"></div>
    </div>
    <footer><p id="dbObjectStatus" class="dbStatus" role="status"></p></footer>
</dialog>
    <section id="dbFilterPanel" class="inlinePanel compactFormPanel" role="dialog" aria-labelledby="dbFilterTitle" hidden>
        <header><h2 id="dbFilterTitle">Column filters</h2><button type="button" data-close aria-label="Close filters">×</button></header>
        <form id="dbFilters">
            <div id="dbFilterRows"></div>
            <div class="toolbar">
                <button class="compactButton" type="button" id="dbAddFilter"><i data-lucide="plus"></i> Add filter</button>
                <button class="compactButton" type="button" id="dbClearFilters">Clear filters</button>
                <button type="submit" class="primary compactButton">Apply</button>
            </div>
        </form>
    </section>
    <dialog id="dbRowDialog" class="drawer" aria-labelledby="dbRowTitle" hidden>
        <form id="dbRowForm">
            <header class="databaseHeader">
                <div><h2 id="dbRowTitle"></h2><p id="dbRowContext"></p></div>
                <button class="iconButton" id="dbCloseRow" type="button" aria-label="Close row form" title="Close"><i data-lucide="x"></i></button>
            </header>
            <div id="dbRowFields"></div>
            <p class="dbStatus" id="dbRowFeedback" role="status"></p>
            <footer class="databaseHeader toolbar">
                <button class="compactButton" id="dbCancelRow" type="button">Cancel</button>
                <button class="compactButton primary" id="dbSaveRow" type="submit"></button>
            </footer>
        </form>
    </dialog>
    <dialog id="dbConnectionDialog" class="drawer" aria-labelledby="dbConnectionTitle" hidden>
        <form method="post" id="dbConnectionForm">
            <header class="databaseHeader">
                <div class="dbDialogTitle"><i data-lucide="database"></i><h2 id="dbConnectionTitle">Add connection</h2></div>
                <button class="iconButton" type="button" data-close-connection aria-label="Close connection form" title="Close"><i data-lucide="x"></i></button>
            </header>
            <div class="dbUrlImport">
                <label>Database engine
                    <select id="dbDriver">
                        <option value="mysql">MySQL / MariaDB</option>
                        <option value="pgsql">PostgreSQL</option>
                        <option value="sqlite">SQLite</option>
                    </select>
                </label>
            </div>
            <div class="dbUrlImport" id="dbUrlImport">
                <label>Connection URL
                    <input type="password" id="dbConnectionUrl" autocomplete="off" spellcheck="false"
                           maxlength="4096" placeholder="mysql://user@localhost/database">
                </label>
                <button type="button" id="dbImportUrl" class="compactButton"><i data-lucide="clipboard-paste"></i> Fill fields</button>
            </div>
            <div class="dbConnectionDetails">
            <fieldset class="dbFields">
                <legend>Connection</legend>
                <label>Connection name <input name="name" maxlength="120" required autofocus></label>
                <label>Database <input name="schema" maxlength="64" required spellcheck="false"></label>
                <label hidden>Schema <input name="namespace" value="public" maxlength="63" required spellcheck="false" disabled></label>
                <label hidden>SQLite file in this workspace
                    <input name="path" maxlength="1024" required spellcheck="false" disabled placeholder="data/site.sqlite">
                </label>
                <details id="dbNewSqlite" hidden>
                    <summary>Create a new SQLite file</summary>
                    <p class="dbStatus">Choose an existing private folder protected from web downloads. This creates an empty file immediately. Closing the form keeps the file.</p>
                    <button type="button" class="compactButton" id="dbInitializeSqlite">Create empty database</button>
                </details>
                <label class="dbConnectionHost">Host <input name="host" value="localhost" maxlength="253" required spellcheck="false"></label>
                <label>Port <input type="number" name="port" value="3306" min="1" max="65535" step="1" required></label>
            </fieldset>
            <fieldset class="dbFields databaseCredentials">
                <legend>Sign-in</legend>
                <label>Username <input name="user" maxlength="256" required autocomplete="off" spellcheck="false"></label>
                <label>Password <input type="password" name="password" maxlength="1024" autocomplete="new-password" aria-describedby="dbPasswordHint"></label>
                <p id="dbPasswordHint" class="dbStatus" hidden>Leave the password blank to keep it. Enter it again if you change the host, port or username.</p>
            </fieldset>
            </div>
            <p id="dbConnectionStatus" class="dbStatus" role="status" aria-live="polite"></p>
            <footer class="toolbar">
                <button class="compactButton" type="submit" value="test"><i data-lucide="plug"></i> Test connection</button>
                <div class="toolbar">
                    <button type="button" class="compactButton" data-close-connection>Cancel</button>
                    <button type="submit" value="save" class="primary compactButton"><i data-lucide="save"></i> Save connection</button>
                </div>
            </footer>
        </form>
    </dialog>
</div>
<?php require __DIR__ . '/databaseTools.php'; ?>
<?php require __DIR__ . '/workbench.php'; ?>
