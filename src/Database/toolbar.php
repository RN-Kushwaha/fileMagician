<?php
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<div class="databaseWorkbenchBar">
    <h1 class="visuallyHidden" id="databaseTitle">Database</h1>
    <nav class="databaseTabbar" id="databaseTabbar" aria-label="Database workbench" hidden>
        <div id="databaseTabs" role="tablist" aria-label="Open tables, queries and diagrams"></div>
        <button class="iconButton" id="databaseNewQuery" type="button" aria-label="New query tab" title="New query tab"><i data-lucide="plus"></i></button>
    </nav>
    <div class="databaseResultsToolbar" id="databaseResultsToolbar" hidden>
        <div class="databaseViewSwitch" role="group" aria-label="Table view">
            <button class="compactButton" id="databaseRowsMode" type="button" aria-label="Rows" title="Rows" aria-pressed="true"><i data-lucide="table-2"></i><span>Rows</span></button>
            <button class="compactButton" id="databaseColumnsMode" type="button" aria-label="Structure" title="Structure" aria-pressed="false"><i data-lucide="columns-3"></i><span>Structure</span></button>
        </div>
    </div>
    <div class="databaseHeaderActions">
        <button class="compactButton" id="databaseTableSqlToggle" type="button" aria-label="Table SQL editor" title="Table SQL editor" aria-expanded="true" aria-controls="databaseTableQueryEditor" hidden><i data-lucide="panel-top"></i><span>Editor</span></button>
        <button class="compactButton" id="databaseSchemaToggle" type="button" aria-label="ER / Schema" title="ER / Schema" aria-pressed="false" aria-controls="databaseDiagram" disabled><i data-lucide="workflow"></i><span>Schema</span></button>
        <button class="compactButton" id="databaseQueryToggle" type="button" aria-label="Query editor" title="Query editor" aria-pressed="false" aria-controls="databaseQueryView"><i data-lucide="code"></i><span>SQL</span></button>
    </div>
    <div class="databaseQueryToolbar">
        <label id="databaseQueryConnectionField" hidden>
            <span class="visuallyHidden">Query connection</span>
            <select id="databaseQueryConnection" form="databaseQueryForm" required disabled></select>
        </label>
        <button type="button" class="compactButton" id="databaseShowTableRows" title="Table rows" aria-label="Table rows" hidden><i data-lucide="table-2"></i><span>Table rows</span></button>
        <button type="button" class="compactButton" id="databaseConsoleToggle" aria-label="Query history" title="Query history" aria-expanded="false" aria-controls="databaseConsole" hidden><i data-lucide="history"></i><span>History</span></button>
        <button type="submit" class="primary compactButton" id="databaseRunQuery" form="databaseQueryForm" aria-label="Run query" title="Run query (Ctrl/Command+Enter)" hidden><i data-lucide="play"></i><span>Run query</span></button>
    </div>
</div>
