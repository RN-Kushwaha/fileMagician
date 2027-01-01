<?php
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<dialog class="drawer dbDrawer" id="dbModel" aria-labelledby="dbModelTitle">
    <header><h2 id="dbModelTitle">Draft tables</h2><button class="compactButton" type="button" data-dismiss>Close</button></header>
    <div class="databaseDrawerBody dbDetails" id="dbModelBody"></div>
</dialog>
<dialog class="drawer dbDrawer" id="dbParameters" aria-labelledby="dbParameterTitle">
    <header><h2 id="dbParameterTitle">Query parameters</h2></header>
    <div class="databaseDrawerBody dbDetails">
        <p class="dbStatus">Enter values for this run. These values stay separate from your saved SQL.</p>
        <div class="dbRule" id="dbBindings"></div>
    </div>
    <footer class="toolbar">
        <button class="compactButton" type="button" id="dbDismissParameters">Cancel</button>
        <button class="compactButton primary" type="button" id="dbSubmitParameters">Run with values</button>
    </footer>
</dialog>
<dialog class="drawer dbDrawer" id="dbWorkbench" aria-labelledby="dbWorkbenchTitle">
    <header>
        <h2 id="dbWorkbenchTitle">Database workbench</h2>
        <button class="iconButton" type="button" aria-label="Close workbench" data-dismiss><i data-lucide="x"></i></button>
    </header>
    <div class="databaseDrawerBody dbDetails">
        <p class="dbStatus" id="dbWorkSource"></p>
        <nav class="dbRule" aria-label="Database tools" id="dbWorkNav">
            <button class="compactButton" type="button" data-view="activity">Activity</button>
            <button class="compactButton" type="button" data-view="catalog">Catalog</button>
            <button class="compactButton" type="button" data-view="recovery">Recovery</button>
            <button class="compactButton" type="button" data-view="plans">Object plans</button>
            <button class="compactButton" type="button" data-view="health">Health</button>
            <button class="compactButton" type="button" data-view="access">Access</button>
            <button class="compactButton" type="button" data-view="compare">Compare</button>
            <button class="compactButton" type="button" data-view="library">Saved queries</button>
            <button class="compactButton" type="button" data-view="dashboard">Dashboards</button>
        </nav>
        <div id="dbWorkPanel"></div>
    </div>
    <footer class="toolbar">
        <span class="dbStatus" id="dbWorkStatus" role="status"></span>
        <button type="button" class="compactButton" data-dismiss>Close</button>
    </footer>
</dialog>
