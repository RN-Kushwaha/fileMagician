<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<main class="builderWorkspace" aria-label="Page workspace">
            <h1 class="visuallyHidden">Page builder</h1>
            <div id="builderLayoutMode" class="compactToolbar" hidden>
                <strong id="builderLayoutModeTitle"></strong>
                <button type="button" id="builderDoneLayout">Back to page</button>
            </div>
            <div id="builderPageWorkspace" class="builderStage" role="tabpanel" aria-label="Page workspace">
                <section id="builderSourcePanel" aria-label="Block HTML source" hidden>
                    <div class="builderSourceBar compactToolbar" role="group" aria-label="Source editor controls">
                        <button id="builderProjectSource" type="button" aria-pressed="true" aria-label="Project files" title="Project files"><i data-lucide="folder" aria-hidden="true"></i><span>Project Files</span></button>
                        <button id="builderBlockSource" type="button" aria-pressed="false" aria-label="Block HTML" title="Block HTML"><i data-lucide="code-xml" aria-hidden="true"></i><span>Block HTML</span></button>
                        <select id="builderHeaderSourcePart" aria-label="Header HTML section" hidden>
                            <option value="">Whole block</option>
                            <option value="navigation">Navigation</option>
                            <option value="top-bar">Top bar</option>
                        </select>
                        <?php button('builderSourceWrap', 'Wrap source lines', 'wrap-text', 'iconButton', ['aria-pressed'=>'false']); ?>
                        <strong id="builderSourceLabel">HTML</strong>
                        <?php button('builderSourceReset', 'Restore generated HTML', 'rotate-ccw', 'iconButton', ['hidden'=>true]); ?>
                    </div>
                    <div class="builderProjectCode">
                        <aside id="builderProjectExplorer" aria-label="Project file explorer">
                            <div class="builderFileSearch toolbarControls">
                                <input id="builderFileSearch" type="search" aria-label="Find project files" placeholder="Find files…">
                                <?php button('builderAddSourceFile', 'Add file', 'plus', 'iconButton', ['aria-controls'=>'builderNewSourceFile', 'aria-expanded'=>'false']); ?>
                            </div>
                            <nav id="builderProjectFiles" aria-label="Project files"></nav>
                        </aside>
                        <div id="builderFileResize" class="resizeGrip" role="separator" tabindex="0" aria-label="Resize file explorer" aria-orientation="vertical" aria-controls="builderProjectExplorer"></div>
                        <div class="builderCodeFile">
                            <div id="builderSourceEditor"></div>
                            <img id="builderSourceImage" alt="" hidden>
                            <video id="builderSourceVideo" controls playsinline preload="metadata" hidden></video>
                        </div>
                    </div>
                    <form id="builderNewSourceFile" class="compactToolbar" hidden>
                        <input aria-label="New file path" placeholder="css/components/header.css" maxlength="96" required>
                        <button type="submit">Add file</button>
                    </form>
                    <p id="builderSourceStatus" class="inspectorHint" role="status"></p>
                </section>
                <div id="builderSourceResize" class="resizeGrip" role="separator" tabindex="0" aria-label="Resize editor and preview" aria-orientation="vertical" aria-controls="builderSourcePanel builderCanvas" hidden></div>
                <div id="builderCanvas">
                    <iframe id="builderPreview" title="Page preview" sandbox="allow-same-origin" referrerpolicy="no-referrer"></iframe>
                    <div id="builderDropLine" aria-hidden="true" hidden></div>
                </div>
            </div>
        </main>
