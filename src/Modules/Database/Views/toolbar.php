<?php
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<div class="databaseWorkbenchBar">
    <h1 class="visuallyHidden" id="dbTitle">Database</h1>
    <nav class="dbTabbar" id="dbTabbar" aria-label="Database workbench" hidden>
        <div id="dbTabs" role="tablist" aria-label="Open tables, queries and diagrams"></div>
        <div class="databaseQueryToolbar toolbarControls">
            <label id="dbQueryConnectionField" hidden>
                <span class="visuallyHidden">Query connection</span>
                <select id="dbQueryConnection" form="dbQueryForm" required disabled></select>
            </label>
            <button class="iconButton" id="dbNewQuery" type="button" aria-label="New query tab" title="New query tab" disabled><i data-lucide="plus"></i></button>
            <button class="compactButton" id="dbTableSqlToggle" type="button" aria-label="Table SQL editor" title="Table SQL editor" aria-expanded="true" aria-controls="dbTableQueryEditor" hidden><i data-lucide="panel-top"></i></button>
            <button type="button" class="compactButton" id="dbShowTableRows" title="Table rows" aria-label="Table rows" hidden><i data-lucide="table-2"></i></button>
            <button type="button" class="compactButton" id="dbConsoleToggle" aria-label="Query history" title="Query history" aria-expanded="false" aria-controls="dbConsole" hidden><i data-lucide="history"></i></button>
            <button type="button" class="compactButton" id="dbCopySql" aria-label="Copy SQL" title="Copy SQL" hidden><i data-lucide="copy"></i></button>
            <button type="submit" class="primary compactButton" id="dbRunQuery" form="dbQueryForm" aria-label="Run query" title="Run query (Ctrl/Command+Enter)" hidden><i data-lucide="play"></i></button>
        </div>
    </nav>
</div>
