<?php
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderDatabaseViews(): void
{
    ?>
<nav class="databaseViews toolbarControls" aria-label="Database views">
    <button class="compactButton" id="dbRowsMode" type="button" aria-label="Data" title="Data" aria-pressed="false" disabled><i data-lucide="table-2"></i><span>Data</span></button>
    <button class="compactButton" id="dbColumnsMode" type="button" aria-label="Structure" title="Structure" aria-pressed="false" disabled><i data-lucide="columns-3"></i><span>Structure</span></button>
    <button class="compactButton" id="dbSchemaToggle" type="button" aria-label="ER Diagram" title="ER Diagram" aria-pressed="false" aria-controls="dbDiagram" disabled><i data-lucide="workflow"></i><span>ER Diagram</span></button>
    <button class="compactButton" id="dbObjectsToggle" type="button" aria-label="Database objects" title="Database objects" aria-controls="dbObjectsDialog" disabled><i data-lucide="layers"></i><span>Objects</span></button>
</nav>
    <?php
}
