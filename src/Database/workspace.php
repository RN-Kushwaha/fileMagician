<?php
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<div class="workspace databaseWorkspace" id="workspaceDatabase">
    <aside class="workspaceSidebar databaseSidebar" id="databaseSidebar" aria-label="Database">
        <div class="databaseConnectionBar" id="databaseConnectionBar">
            <label class="databasePicker" hidden>
                <i data-lucide="database"></i>
                <select id="databaseConnectionPicker" aria-label="Active database connection"></select>
            </label>
            <button class="iconButton" id="databaseConnectionMenuButton" type="button" aria-label="Connection actions" title="Connection actions" popovertarget="databaseConnectionMenu" hidden><i data-lucide="ellipsis"></i></button>
            <button class="iconButton" id="databaseRefreshConnections" type="button" aria-label="Refresh connections" title="Refresh connections"><i data-lucide="refresh-cw"></i></button>
            <button class="iconButton" id="databaseAddConnection" type="button" aria-haspopup="dialog" aria-label="Add connection" title="Add connection"><i data-lucide="plus"></i></button>
        </div>
        <div class="menu" id="databaseConnectionMenu" popover aria-label="Connection actions">
            <button id="databasePinConnection" type="button"><i data-lucide="star"></i><span>Pin connection</span></button>
            <button id="databaseEditConnection" type="button"><i data-lucide="pencil"></i> Edit connection</button>
            <button id="databaseTestConnection" type="button"><i data-lucide="plug"></i> Test connection</button>
            <button id="databaseDeleteConnection" class="danger" type="button"><i data-lucide="trash-2"></i> Delete connection</button>
        </div>
        <div class="databaseTableHeader" id="databaseTableHeader" hidden>
            <div><h3>Tables</h3><span id="databaseTableCount" aria-live="polite"></span></div>
            <label class="databaseConnectionSearch">
                <i data-lucide="search"></i>
                <input id="databaseFindTable" type="search" aria-label="Search tables" placeholder="Filter tables…" autocomplete="off">
            </label>
        </div>
        <p id="databaseConnectionsStatus" class="databaseStatus" role="status"></p>
        <button class="compactButton" id="databaseRetryTables" type="button" hidden><i data-lucide="refresh-cw"></i> Retry tables</button>
        <nav id="databaseTableList" aria-label="Tables"></nav>
    </aside>
    <div class="resizeGrip sidebarGrip" role="separator" tabindex="0" aria-label="Resize sidebar" aria-orientation="vertical" aria-valuemin="180" aria-valuemax="800"></div>
    <main class="databaseMain" aria-labelledby="databaseTitle">
        <div id="databaseEmpty" class="databaseEmpty">
            <i data-lucide="table-2"></i>
            <p class="databaseStatus" id="databaseEmptyStatus" role="status">Select a database connection in the sidebar.</p>
        </div>
        <section class="databaseContent" id="databaseBrowse" role="tabpanel" aria-label="Table browser" hidden>
            <div id="databaseTableQueryEditor"></div>
            <div class="databaseContent" id="databaseTableQueryResults" hidden></div>
            <div class="databaseContent" id="databaseTablePreview">
                <div class="databaseResultsTools" id="databaseResultsTools" hidden>
                    <label class="databaseConnectionSearch"><i data-lucide="search"></i><input type="search" id="databaseFindRow" placeholder="Find on this page…" aria-label="Find rows on this page"></label>
                    <button class="compactButton" title="Column filters" aria-label="Filters" id="databaseFilterToggle" type="button" aria-expanded="false" aria-controls="databaseFilters" hidden><i data-lucide="list-filter"></i><span>Filters</span></button>
                    <div class="databaseRowActions" id="databaseRowActions" role="group" aria-label="Row actions" hidden>
                        <button class="iconButton" id="databaseInsertRow" type="button" title="Insert row" aria-label="Insert row"><i data-lucide="plus"></i></button>
                        <button class="iconButton" id="databaseEditRow" type="button" title="Edit selected row" aria-label="Edit selected row" disabled><i data-lucide="pencil"></i></button>
                        <button class="iconButton" id="databaseDuplicateRow" type="button" title="Duplicate selected row" aria-label="Duplicate selected row" disabled><i data-lucide="copy"></i></button>
                        <button class="iconButton danger" id="databaseDeleteRow" type="button" title="Delete selected row" aria-label="Delete selected row" disabled><i data-lucide="trash-2"></i></button>
                    </div>
                </div>
                <form id="databaseFilters" class="databaseFilters" hidden>
                    <div id="databaseFilterRows"></div>
                    <div class="databaseFilterActions">
                        <button class="compactButton" type="button" id="databaseAddFilter"><i data-lucide="plus"></i> Add filter</button>
                        <button class="compactButton" type="button" id="databaseClearFilters">Clear filters</button>
                        <button type="submit" class="primary compactButton">Apply</button>
                    </div>
                </form>
                <div class="databaseRowStatus">
                    <p id="databaseStatus" class="databaseStatus" role="status"></p>
                    <button class="compactButton" id="databaseRetryRows" type="button" hidden><i data-lucide="refresh-cw"></i> Retry</button>
                </div>
                <div class="databaseGrid" id="databaseGrid" role="region" aria-label="Table rows" tabindex="0" hidden></div>
                <div class="databaseStructure" id="databaseStructure" aria-label="Table structure" hidden>
                    <details class="databaseSchemaEditor" id="databaseSchemaEditor" hidden>
                        <summary>Stage schema changes <output id="databaseSchemaCount"></output></summary>
                        <form id="databaseSchemaStage" class="databaseSchemaForm">
                            <label>Change
                                <select id="databaseSchemaKind">
                                    <option value="addColumn">Add column</option>
                                    <option value="renameColumn">Rename column</option>
                                    <option value="dropColumn">Drop column</option>
                                    <option value="addIndex">Add index</option>
                                    <option value="renameIndex">Rename index</option>
                                    <option value="dropIndex">Drop index</option>
                                </select>
                            </label>
                            <label id="databaseSchemaSourceField"><span>Column or index</span><select id="databaseSchemaSource"></select></label>
                            <label id="databaseSchemaNameField">Name<input id="databaseSchemaName" maxlength="64" autocomplete="off"></label>
                            <label id="databaseSchemaTypeField">Type<select id="databaseSchemaType"></select></label>
                            <fieldset id="databaseIndexColumns" hidden>
                                <legend>Index columns in order</legend>
                                <div><select id="databaseIndexColumn" aria-label="Index column"></select>
                                    <button type="button" id="databaseAddIndexColumn" class="compactButton">Add column</button></div>
                                <ol id="databaseIndexColumnOrder"></ol>
                            </fieldset>
                            <button type="submit" class="compactButton" id="databaseStageChange">Stage change</button>
                        </form>
                        <ol id="databaseSchemaChanges"></ol>
                        <div class="databaseSchemaActions">
                            <button type="button" id="databaseDiscardSchema" class="compactButton">Discard batch</button>
                            <button type="button" id="databaseReviewSchema" class="compactButton">Preview SQL</button>
                        </div>
                        <div id="databaseSchemaReview" hidden>
                            <pre id="databaseSchemaSql" tabindex="0" aria-label="SQL preview"></pre>
                            <p id="databaseSchemaWarning">Applying the batch changes the table immediately.</p>
                            <button type="button" id="databaseApplySchema" class="compactButton primary">Apply changes</button>
                        </div>
                        <p id="databaseSchemaStatus" class="databaseStatus" role="status"></p>
                    </details>
                    <div id="databaseStructureBody" class="databaseInspectorLayout">
                        <div class="databaseGrid" id="databaseStructureColumns" role="region" aria-label="Column definitions" tabindex="0"></div>
                    </div>
                </div>
                <footer class="databasePager" id="databasePager" hidden>
                    <span id="databaseRowCount" role="status"></span>
                    <span id="databaseRowDuration"></span>
                    <nav id="databasePageNavigation" aria-label="Database pages">
                        <button class="iconButton" type="button" id="databasePrevious" title="Previous page" aria-label="Previous page"><i data-lucide="chevron-left"></i></button>
                        <span id="databasePage"></span>
                        <button class="iconButton" type="button" id="databaseNext" title="Next page" aria-label="Next page"><i data-lucide="chevron-right"></i></button>
                    </nav>
                </footer>
            </div>
        </section>
        <section class="databaseContent" id="databaseQueryView" role="tabpanel" aria-label="Query editor" hidden>
            <form id="databaseQueryForm">
                <textarea id="databaseSql" aria-label="SQL query" aria-describedby="databaseQueryHint" spellcheck="false" autocapitalize="off" autocomplete="off" maxlength="8192" placeholder="SELECT * FROM table_name LIMIT 25;"></textarea>
                <p id="databaseQueryHint" class="databaseStatus">Read-only SELECT from one base table.</p>
            </form>
            <div class="databaseContent" id="databaseQueryResults">
                <p id="databaseQueryStatus" class="databaseStatus" role="status" hidden></p>
                <div class="databaseGrid" id="databaseQueryGrid" role="region" aria-label="Query results" tabindex="0" hidden></div>
            </div>
        </section>
        <section class="databaseContent databaseDiagram" id="databaseDiagram" role="tabpanel" aria-label="ER schema diagram" hidden>
            <div class="databaseDiagramToolbar">
                <select id="databaseDiagramConnection" aria-label="Schema connection"></select>
                <label class="databaseConnectionSearch">
                    <i data-lucide="search"></i><input id="databaseDiagramSearch" type="search" aria-label="Find tables in diagram" placeholder="Find tables…">
                </label>
                <div class="databaseDiagramZoom" role="group" aria-label="Diagram zoom">
                    <button class="iconButton" id="databaseDiagramZoomOut" type="button" title="Zoom out" aria-label="Zoom out"><i data-lucide="minus"></i></button>
                    <output id="databaseDiagramScale">100%</output>
                    <button class="iconButton" id="databaseDiagramZoomIn" type="button" title="Zoom in" aria-label="Zoom in"><i data-lucide="plus"></i></button>
                    <button class="iconButton" id="databaseDiagramFit" type="button" title="Fit diagram" aria-label="Fit diagram"><i data-lucide="maximize"></i></button>
                    <button class="iconButton" id="databaseDiagramRefresh" type="button" title="Refresh diagram" aria-label="Refresh diagram"><i data-lucide="refresh-cw"></i></button>
                </div>
            </div>
            <p class="databaseStatus databaseDiagramStatus" id="databaseDiagramStatus" role="status"></p>
            <div id="databaseDiagramBody" class="databaseInspectorLayout">
                <div class="databaseDiagramViewport" id="databaseDiagramViewport" tabindex="0" aria-label="Scrollable relationship diagram">
                    <div id="databaseDiagramExtent">
                        <div id="databaseDiagramCanvas" class="databaseDiagramCanvas"></div>
                    </div>
                </div>
            </div>
            <details class="databaseDiagramRelationships" id="databaseDiagramRelationships" hidden>
                <summary>Foreign keys <span id="databaseDiagramKeyCount"></span></summary>
                <ul id="databaseDiagramKeyList"></ul>
            </details>
        </section>
        <aside id="databaseInspector" aria-labelledby="databaseInspectorTitle" hidden>
            <header>
                <h3 id="databaseInspectorTitle"></h3>
                <button class="iconButton" id="databaseInspectRows" type="button" aria-label="Open table rows" title="Open table rows" hidden><i data-lucide="table-2"></i></button>
                <button class="iconButton" id="databaseInspectRefresh" type="button" aria-label="Refresh table structure" title="Refresh table structure"><i data-lucide="refresh-cw"></i></button>
                <button class="iconButton" id="databaseInspectClose" type="button" aria-label="Close table inspector" title="Close table inspector" hidden><i data-lucide="x"></i></button>
            </header>
            <p class="databaseStatus" id="databaseInspectStatus" role="status"></p>
            <div id="databaseInspectDetails"></div>
        </aside>
        <section class="databaseConsole" id="databaseConsole" aria-labelledby="databaseConsoleTitle" hidden>
            <div class="databaseConsoleGrip" id="databaseConsoleGrip" role="separator" aria-label="Resize query history"
                 aria-orientation="horizontal" aria-valuemin="80" aria-valuenow="160" aria-valuemax="400" tabindex="0"></div>
            <header>
                <h2 id="databaseConsoleTitle">Query history <span id="databaseConsoleCount">0</span></h2>
                <div class="databaseHeaderActions">
                    <button class="iconButton" type="button" id="databaseConsoleClear" title="Clear query history" aria-label="Clear query history"><i data-lucide="trash-2"></i></button>
                    <button class="iconButton" type="button" id="databaseConsoleClose" title="Close query history" aria-label="Close query history"><i data-lucide="x"></i></button>
                </div>
            </header>
            <div class="databaseConsoleBody" id="databaseConsoleBody" tabindex="0">
                <p id="databaseConsoleEmpty" class="databaseStatus">Query activity appears here.</p>
                <table id="databaseConsoleLog" hidden>
                    <thead><tr><th scope="col">Time</th><th scope="col">Status</th><th scope="col">Query</th><th scope="col">Details</th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
        </section>
    </main>
    <dialog id="databaseRowDialog" aria-labelledby="databaseRowTitle">
        <form id="databaseRowForm">
            <header class="databaseHeader">
                <div><h2 id="databaseRowTitle"></h2><p id="databaseRowContext"></p></div>
                <button class="iconButton" id="databaseCloseRow" type="button" aria-label="Close row form" title="Close"><i data-lucide="x"></i></button>
            </header>
            <div id="databaseRowFields"></div>
            <p class="databaseStatus" id="databaseRowFeedback" role="status"></p>
            <footer class="databaseHeader">
                <button class="compactButton" id="databaseCancelRow" type="button">Cancel</button>
                <button class="compactButton primary" id="databaseSaveRow" type="submit"></button>
            </footer>
        </form>
    </dialog>
    <dialog id="databaseConnectionDialog" aria-labelledby="databaseConnectionTitle">
        <form method="post" id="databaseConnectionForm">
            <header class="databaseHeader">
                <div class="databaseDialogTitle"><i data-lucide="database"></i><h2 id="databaseConnectionTitle">Add connection</h2></div>
                <button class="iconButton" type="button" data-close-connection aria-label="Close connection form" title="Close"><i data-lucide="x"></i></button>
            </header>
            <div class="databaseUrlImport" id="databaseUrlImport">
                <label>Connection URL
                    <input type="password" id="databaseConnectionUrl" autocomplete="off" spellcheck="false"
                           maxlength="4096" placeholder="mysql://user@localhost/database">
                </label>
                <button type="button" id="databaseImportUrl" class="compactButton"><i data-lucide="clipboard-paste"></i> Fill fields</button>
            </div>
            <div class="databaseConnectionDetails">
            <fieldset class="databaseConnectionFields">
                <legend>MySQL / MariaDB server</legend>
                <label>Connection name <input name="name" maxlength="120" required autofocus></label>
                <label>Database <input name="schema" maxlength="64" required spellcheck="false"></label>
                <label class="databaseConnectionHost">Host <input name="host" value="localhost" maxlength="253" required spellcheck="false"></label>
                <label>Port <input type="number" name="port" value="3306" min="1" max="65535" step="1" required></label>
            </fieldset>
            <fieldset class="databaseConnectionFields databaseCredentials">
                <legend>Sign-in</legend>
                <label>Username <input name="user" maxlength="256" required autocomplete="off" spellcheck="false"></label>
                <label>Password <input type="password" name="password" maxlength="1024" autocomplete="new-password" aria-describedby="databasePasswordHint"></label>
                <p id="databasePasswordHint" class="databaseStatus" hidden>Leave the password blank to keep it. Enter it again if you change the host, port or username.</p>
            </fieldset>
            </div>
            <p id="databaseConnectionStatus" class="databaseStatus" role="status" aria-live="polite"></p>
            <footer class="databaseHeaderActions">
                <button class="compactButton" type="submit" value="test"><i data-lucide="plug"></i> Test connection</button>
                <div class="databaseHeaderActions">
                    <button type="button" class="compactButton" data-close-connection>Cancel</button>
                    <button type="submit" value="save" class="primary compactButton"><i data-lucide="save"></i> Save connection</button>
                </div>
            </footer>
        </form>
    </dialog>
</div>
