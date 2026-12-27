<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<section id="builderProjectManager" class="drawer" role="dialog" aria-labelledby="builderProjectManagerTitle" hidden>
        <header>
            <h2 id="builderProjectManagerTitle">Manage Projects</h2>
            <button type="button" class="iconButton" data-close aria-label="Close Manage Projects">×</button>
        </header>
        <input id="builderManagedProjectSearch" type="search" aria-label="Find builder projects" placeholder="Find projects…">
        <p id="builderManagedProjectStatus" class="inspectorHint" role="status" hidden></p>
        <ul id="builderManagedProjects" aria-label="Builder projects"></ul>
    </section>
    <section id="builderProjectPanel" class="drawer builderTemplateDrawer" role="dialog" aria-labelledby="builderProjectTitle" hidden>
        <header><h2 id="builderProjectTitle">New project</h2><button type="button" class="iconButton" data-close aria-label="Close">×</button></header>
        <form id="builderProjectForm">
            <div class="builderTemplateFields">
                <label class="inspectorField"><span>Project name</span><input id="builderProjectName" required maxlength="120"></label>
                <label class="inspectorField"><span>Site theme</span><select id="builderStarterTheme"></select></label>
                <label class="inspectorField"><span>Site width</span><select id="builderStarterWidth"><option value="full">Full width</option><option value="contained">Contained</option></select></label>
            </div>
            <div class="builderTemplateWorkspace">
                <div class="builderTemplateOptions">
                    <div id="builderStarterSites" class="builderTemplateCards" role="group" aria-label="Starter sites"></div>
                    <fieldset id="builderProjectPagesPanel">
                        <legend>Pages to include</legend>
                        <ul id="builderProjectPages"></ul>
                    </fieldset>
                </div>
                <div class="builderTemplatePreview">
                    <div class="builderTemplatePreviewBar">
                        <h3 id="builderProjectPreviewTitle"></h3>
                        <div class="toolbarControls" role="group" aria-label="Project preview size">
                            <button type="button" class="iconButton" id="builderStarterDesktop" aria-pressed="true" aria-label="Desktop project preview" title="Desktop preview"><i data-lucide="monitor" aria-hidden="true"></i></button>
                            <button type="button" class="iconButton" id="builderStarterMobile" aria-pressed="false" aria-label="Mobile project preview" title="Mobile preview"><i data-lucide="smartphone" aria-hidden="true"></i></button>
                        </div>
                    </div>
                    <iframe id="builderProjectPreview" sandbox="allow-same-origin" title="Starter site preview"></iframe>
                </div>
            </div>
            <div class="compactToolbar builderPageCommands">
                <span id="builderProjectPageCount" role="status"></span>
                <button type="submit" class="primary">Create project</button>
            </div>
            <p id="builderProjectError" class="inspectorHint" role="status"></p>
        </form>
    </section>
