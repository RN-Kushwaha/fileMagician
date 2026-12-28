<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<aside id="tools" class="workspaceSidebar studioSidebar" aria-label="Page assets">
            <div class="studioAssets">
                <div class="studioMobileTools"><button id="hideTools" type="button" aria-label="Hide page blocks">×</button></div>
                <section class="assetLibrary builderLibrary" aria-label="Site pages and blocks">
                    <div class="builderProjectPicker toolbarControls">
                        <select id="builderProjectPicker" aria-label="Builder project"></select>
                        <?php
                        button('builderNewProject', 'New project', 'plus', 'iconButton', ['aria-haspopup'=>'dialog']);
                        button('builderManageProjects', 'Manage Projects', 'folders', 'iconButton', ['aria-haspopup'=>'dialog', 'aria-controls'=>'builderProjectManager']);
                        button('builderDeleteProject', 'Delete builder project', 'trash-2', 'iconButton danger', ['hidden'=>true]);
                        ?>
                    </div>
                    <span id="builderSiteLabel" hidden><?= $escape($builderContext) ?></span>
                    <div class="builderPaletteTabs toolbarControls" aria-label="Page tools" role="tablist">
                        <button type="button" id="builderPresetsTab" role="tab" aria-controls="builderComponents" aria-selected="true">Components</button>
                        <button type="button" id="builderImagesTab" role="tab" aria-controls="builderImages" aria-selected="false" tabindex="-1">Media</button>
                        <button type="button" id="builderIconsTab" role="tab" aria-controls="builderIcons" aria-selected="false" tabindex="-1">Icons</button>
                    </div>
                    <div id="builderComponents" class="builderLibraryPanel" role="tabpanel" aria-labelledby="builderPresetsTab">
                        <div class="builderPresetFilters">
                            <select id="builderPresetCategory" aria-label="Component category"></select>
                            <input id="builderPresetSearch" type="search" aria-label="Search component presets" placeholder="Search components">
                        </div>
                        <div id="builderPresets" aria-label="Component library"></div>
                        <p id="builderSavedHint" class="inspectorHint" role="status" hidden></p>
                        <p id="builderPresetEmpty" class="inspectorHint" role="status" hidden>No matching components.</p>
                    </div>
                    <div id="builderImages" class="builderLibraryPanel" role="tabpanel" aria-labelledby="builderImagesTab" hidden>
                        <div class="builderPresetFilters builderMediaFilters">
                            <input id="builderImageSearch" type="search" aria-label="Search media" placeholder="Search media">
                            <select id="builderMediaSource" aria-label="Media collection">
                                <option value="">All collections</option>
                                <option value="builtin">Installation</option>
                                <option value="shared">Shared</option>
                                <option value="project">Project</option>
                                <option value="editor">Image Editor</option>
                            </select>
                            <select id="builderMediaType" aria-label="Media type filter">
                                <option value="">All media</option><option value="image">Images</option><option value="video">Videos</option>
                            </select>
                            <button type="button" id="builderMediaRefresh">Refresh library</button>
                        </div>
                        <p id="builderMediaStatus" role="status" class="inspectorHint"></p>
                        <div id="builderImageGroups"></div>
                        <button type="button" id="builderMediaMore" hidden>Show more media</button>
                    </div>
                    <div id="builderIcons" class="builderLibraryPanel" role="tabpanel" aria-labelledby="builderIconsTab" hidden>
                        <div class="builderIconControls toolbarControls">
                            <div class="builderIconFilters">
                                <input id="builderIconSearch" type="search" aria-label="Search icons and shapes" placeholder="Search icons">
                                <select id="builderIconCategory" aria-label="Icon category"></select>
                            </div>
                            <div class="builderIconTarget">
                                <label for="builderIconTarget">Apply to</label>
                                <select id="builderIconTarget" aria-label="Apply icon to"></select>
                                <?php button('builderClearIcon', 'Remove icon', 'trash-2', 'iconButton', ['hidden'=>true]); ?>
                            </div>
                            <div id="builderIconOptions" hidden>
                                <label class="inspectorField"><span>Position</span><select id="builderIconPosition" aria-label="Icon position"></select></label>
                                <label class="inspectorField"><span>Hover effect</span><select id="builderIconAnimation" aria-label="Icon hover effect"></select></label>
                                <label class="inspectorField" id="builderIconOffsetField" hidden><span>After character</span><input id="builderIconOffset" type="number" min="0" max="4000" placeholder="Middle"></label>
                            </div>
                        </div>
                        <div id="builderIconResults">
                            <div class="builderPalette toolbarControls" id="builderIconChoices"></div>
                            <div id="builderIconSentinel" aria-hidden="true" hidden></div>
                        </div>
                    </div>
                </section>
            </div>
        </aside>
