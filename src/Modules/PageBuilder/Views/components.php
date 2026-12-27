<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<section id="builderComponentPreviewPanel" class="drawer builderTemplateDrawer" role="dialog" aria-labelledby="builderComponentPreviewTitle" hidden>
        <header><h2 id="builderComponentPreviewTitle"></h2><button type="button" class="iconButton" data-close aria-label="Close preview">×</button></header>
        <div class="builderTemplatePreview">
            <iframe id="builderComponentPreview" sandbox="allow-same-origin" title="Component preview"></iframe>
        </div>
        <div class="compactToolbar builderPageCommands"><button id="builderInsertPreviewedComponent" type="button" class="primary">Add component</button></div>
    </section>
    <section id="builderSaveComponentPanel" class="inlinePanel" role="dialog" aria-labelledby="builderSaveComponentTitle" hidden>
        <header><h2 id="builderSaveComponentTitle">Save component</h2><button type="button" class="iconButton" data-close aria-label="Close">×</button></header>
        <form id="builderSaveComponentForm">
            <label class="inspectorField"><span>Component name</span><input id="builderComponentName" required maxlength="100"></label>
            <div class="compactToolbar builderPageCommands"><button type="submit" class="primary">Save to library</button></div>
            <p id="builderComponentError" class="inspectorHint" role="status"></p>
        </form>
    </section>
    <div id="builderPageMenu" class="menu" popover="manual" aria-label="Page actions">
        <button type="button" data-page-action="duplicate"><i data-lucide="copy" aria-hidden="true"></i>Duplicate page</button>
        <button type="button" data-page-action="delete" class="danger"><i data-lucide="trash-2" aria-hidden="true"></i>Delete page</button>
    </div>
