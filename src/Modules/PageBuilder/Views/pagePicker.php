<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<section id="builderPagePicker" class="drawer builderTemplateDrawer" role="dialog" aria-labelledby="builderPagePickerTitle" hidden>
        <header><h2 id="builderPagePickerTitle">Add a page</h2><button type="button" class="iconButton" data-close aria-label="Close">×</button></header>
        <form id="builderPageForm">
            <div class="builderTemplateFields">
                <label class="inspectorField"><span>Site type</span><select id="builderIndustry"></select></label>
                <label class="inspectorField"><span>Page name</span><input id="builderPageName" required maxlength="120"></label>
                <label class="inspectorField"><span>Page layout</span><select id="builderNewPageLayout"></select></label>
            </div>
            <div class="builderTemplateWorkspace">
                <div class="builderTemplateOptions">
                    <div id="builderPageTemplates" class="builderTemplateCards" role="group" aria-label="Page templates"></div>
                </div>
                <div class="builderTemplatePreview">
                    <h3 id="builderPagePreviewTitle"></h3>
                    <iframe id="builderPagePreview" sandbox title="Page template preview"></iframe>
                </div>
            </div>
            <div class="compactToolbar builderPageCommands">
                <button type="submit" class="primary">Add page</button>
            </div>
        </form>
    </section>
