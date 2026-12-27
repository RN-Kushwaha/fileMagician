<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$builderProject = FileMagician\Storage\Projects::name();
$builderScope = $builderProject === null || ($_GET['scope'] ?? null) === 'account' ? 'account' : 'project';
$builderContext = $builderScope === 'account' ? 'Account sandbox' : $builderProject;
$draftProject = $builderScope === 'project' ? FileMagician\Storage\Projects::id() : 'account';
$siteParam = $_GET['site'] ?? null;
$builderSite = is_string($siteParam) && preg_match('/^[a-f0-9]{32}$/D', $siteParam) ? $siteParam : '';
$builderDraftKey = hash('sha256', FM_PUBLIC . "\0" . $draftProject . "\0" . strtolower(loginCredentials()['email']) . ($builderSite === '' ? '' : "\0" . $builderSite));
fileMagicianPolicy(httpsImages:true, httpsMedia:true, mapPreview:true, socialPreview:true);
$escape = static fn(string $text): string => h($text, ENT_QUOTES | ENT_SUBSTITUTE);
?>
<!doctype html>
<html lang="en" data-sidebar-width-key="fileMagician.builderSidebarWidth">
<head>
    <?php renderPageHead('Page builder · ' . $builderContext, csrfToken(), sidebar: true); ?>
</head>
<body class="studio builderPage" data-page="builder" data-route-config="<?= $escape(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= $escape(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" data-builder-scope="<?= $builderScope ?>" data-builder-site="<?= $builderSite ?>" data-builder-draft-key="<?= $builderDraftKey ?>">
    <?php renderPagebar('builder', builderProject: $builderProject, builderScope: $builderScope); ?>
    <div id="builder" class="studioBody" aria-busy="true">
        <aside id="tools" class="workspaceSidebar studioSidebar" aria-label="Page assets">
            <div class="studioAssets">
                <div class="studioMobileTools"><button id="hideTools" type="button" aria-label="Hide page blocks">×</button></div>
                <section class="assetLibrary builderLibrary" aria-label="Site pages and blocks">
                    <div class="builderProjectPicker toolbarControls">
                        <select id="builderProjectPicker" aria-label="Builder project"></select>
                        <?php button('builderNewProject', 'New project', 'plus', 'iconButton', ['aria-haspopup'=>'dialog']); ?>
                        <?php button('builderManageProjects', 'Manage Projects', 'folders', 'iconButton', ['aria-haspopup'=>'dialog', 'aria-controls'=>'builderProjectManager']); ?>
                        <?php button('builderDeleteProject', 'Delete builder project', 'trash-2', 'iconButton danger', ['hidden'=>true]); ?>
                    </div>
                    <span id="builderSiteLabel" hidden><?= $escape($builderContext) ?></span>
                    <div class="builderPaletteTabs toolbarControls" aria-label="Page tools" role="tablist">
                        <button type="button" id="builderPresetsTab" role="tab" aria-controls="builderComponents" aria-selected="true">Components</button>
                        <button type="button" id="builderImagesTab" role="tab" aria-controls="builderImages" aria-selected="false" tabindex="-1">Images</button>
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
                        <label class="inspectorField"><span class="visuallyHidden">Search images</span><input id="builderImageSearch" type="search" placeholder="Search images"></label>
                        <div id="builderImageGroups"></div>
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
        <?php renderSidebarGrip(); ?>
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
        <aside id="inspector" class="workspaceSidebar studioSidebar" aria-label="Page inspector">
            <div class="inspectorLayout">
                <div class="studioMobileTools"><button id="hideInspector" type="button" aria-label="Hide inspector">×</button></div>
                <nav class="inspectorTabs" aria-label="Inspector panels">
                    <?php foreach ([
                        ['Outline', 'Outline', 'list-tree'], ['Block', 'Block properties', 'layers-2'],
                        ['Page', 'Page settings', 'sliders-horizontal'], ['Layout', 'Site layouts', 'layout-template'],
                        ['Theme', 'Site theme', 'palette'], ['Motion', 'Animation', 'sparkles'],
                        ['Publish', 'SEO and publishing', 'globe'],
                    ] as [$panel, $label, $icon]): ?>
                        <?php button('builder' . $panel . 'Tab', $label, $icon, '',
                            ['aria-controls'=>'builder' . $panel . 'Panel', 'aria-pressed'=>$panel === 'Block' ? 'true' : 'false']); ?>
                    <?php endforeach ?>
                </nav>
                <div class="inspectorContent">
                    <section id="builderOutlinePanel" aria-label="Outline" hidden>
                        <ol id="builderOutline" aria-label="Block order"></ol>
                    </section>
                    <section id="builderBlockPanel" aria-label="Block properties">
                        <div id="builderProperties"></div>
                    </section>
                    <section id="builderPagePanel" aria-label="Page settings" hidden>
                        <h3>Page settings</h3>
                        <label class="inspectorField"><span>Title</span><input id="builderTitle" maxlength="120"></label>
                        <div class="compactToolbar builderPageCommands">
                            <button type="button" id="builderRemovePage" class="danger">Remove page</button>
                        </div>
                        <h3>Site draft</h3>
                        <label class="inspectorField"><span>Site name</span><input id="builderSiteName" maxlength="120"></label>
                        <div class="compactToolbar builderPageCommands">
                            <button type="button" id="builderSiteJson">Download site JSON</button>
                        </div>
                    </section>
                    <section id="builderLayoutPanel" aria-label="Site layouts" hidden>
                        <label class="inspectorField"><span>Current page layout</span><select id="builderCurrentLayout"></select></label>
                        <div id="builderLayoutActions"></div>
                        <form id="builderAddLayoutForm">
                            <label class="inspectorField"><span>New layout name</span><input id="builderNewLayoutName" maxlength="80" required></label>
                            <button type="submit">Create layout from this page</button>
                        </form>
                    </section>
                    <section id="builderThemePanel" aria-label="Site theme" hidden>
                        <?php numberField('builderSiteFontSize', 'Page base font size (px)', 10, 32, step: 1); ?>
                        <label class="inspectorField"><span>Site width</span><select id="builderSiteWidth"><option value="contained">Contained (1060 px)</option><option value="full">Full width</option></select></label>
                        <label class="inspectorField"><span>Page color mode</span><select id="builderAppearanceMode">
                            <option value="light">Light</option><option value="dark">Dark</option><option value="system">Follow device</option>
                        </select></label>
                        <label class="inspectorCheck"><input id="builderAppearanceToggle" type="checkbox"><span>Let visitors switch color mode</span></label>
                        <label class="inspectorField"><span>Visitor color control</span><select id="builderThemeControl"><option value="toggle">Light and dark icon</option><option value="system">Light, dark, and system menu</option></select></label>
                        <label class="inspectorField"><span>Switcher placement</span><select id="builderThemePlacement">
                            <option value="header-start">Start of header</option>
                            <option value="header">End of header</option>
                            <option value="menu-start">Before menu links</option>
                            <option value="menu">After menu links</option>
                            <option value="menu-custom" hidden>Between menu items</option>
                            <option value="topbar">Top bar</option>
                            <option value="below">Below page content</option>
                        </select></label>
                        <label class="inspectorField"><span>Switcher shape</span><select id="builderThemeShape">
                            <option value="theme">Use theme radius</option><option value="circle">Circle</option><option value="square">Square</option>
                        </select></label>
                        <label class="inspectorCheck"><input id="builderThemeBorder" type="checkbox"><span>Show switcher border</span></label>
                        <details class="builderSettingsGroup">
                            <summary>Component defaults</summary>
                            <?php foreach ([
                                ['ComponentRadius', 'Page component radius', 'Card radius'],
                                ['HeaderRadius', 'Header radius'], ['TopBarRadius', 'Top bar radius'], ['FooterRadius', 'Footer radius'],
                                ['ComponentPaddingBlock', 'Default vertical padding', 'Theme default'],
                                ['ComponentPaddingInline', 'Default horizontal padding', 'Theme default'],
                            ] as $field): ?>
                                <?php numberField('builder' . $field[0], $field[1] . ' (px)', 0, 96, $field[2] ?? null); ?>
                            <?php endforeach ?>
                        </details>
                        <label class="inspectorField"><span>Edit palette</span><select id="builderEditPalette">
                            <option value="light">Light palette</option><option value="dark">Dark palette</option>
                        </select></label>
                        <label class="inspectorField"><span>Preview color mode</span><select id="builderPreviewTheme">
                            <option value="">Site default</option><option value="light">Light</option><option value="dark">Dark</option>
                        </select></label>
                        <div id="builderSkin" class="builderThemeCards" role="group" aria-label="Theme presets"></div>
                        <div id="builderThemeControls"></div>
                    </section>
                    <section id="builderMotionPanel" aria-label="Animation" hidden>
                        <label class="inspectorField"><span>Apply to</span><select id="builderMotionBlock"></select></label>
                        <p id="builderMotionOverride" class="inspectorHint" hidden></p>
                        <label class="inspectorField" id="builderMotionStaggerLabel">
                            <span>Stagger between sections (ms)</span>
                            <input id="builderMotionStagger" type="number" min="0" max="300" step="1">
                        </label>
                        <label class="inspectorField"><span>Effect</span><select id="builderMotionEffect"></select></label>
                        <div id="builderMotionSettings" hidden>
                            <label class="inspectorField"><span>Trigger</span><select id="builderMotionTrigger">
                                <option value="scroll">Enters viewport on scroll</option>
                                <option value="load">On page load</option>
                            </select></label>
                            <div class="builderMotionTiming">
                                <?php numberField('builderMotionDuration', 'Duration (ms)', 100, 2000, step: 1); ?>
                                <?php numberField('builderMotionDelay', 'Delay (ms)', 0, 1500, step: 1); ?>
                            </div>
                            <label class="inspectorCheck" id="builderMotionRepeatLabel"><input id="builderMotionRepeat" type="checkbox"><span>Replay on re-entry</span></label>
                        </div>
                        <div id="builderMotionPreviewControls" class="compactToolbar builderPageCommands" hidden>
                            <button id="builderMotionPreview" type="button">Preview animation</button>
                            <span id="builderMotionPreference" class="inspectorHint" hidden>Reduced motion is enabled on this device.</span>
                        </div>
                    </section>
                    <section id="builderPublishPanel" aria-label="SEO and publishing" hidden>
                        <label class="inspectorCheck"><input id="builderLazyMedia" type="checkbox"><span>Lazy-load images, videos, and embeds</span></label>
                        <details class="builderSettingsGroup" open>
                            <summary>Page SEO</summary>
                            <label class="inspectorField"><span>URL slug</span><input id="builderSeoslug" maxlength="64" pattern="[a-z0-9][a-z0-9-]*"></label>
                            <code id="builderPublicAddress"></code>
                            <label class="inspectorField"><span>Search title</span><input id="builderSeotitle" maxlength="120"></label>
                            <label class="inspectorField"><span>Meta description</span><textarea id="builderSeodescription" maxlength="320"></textarea></label>
                            <label class="inspectorField"><span>Meta keywords</span><input id="builderSeokeywords" maxlength="300"></label>
                            <label class="inspectorField"><span>Social preview image URL</span><input id="builderSeoimage" type="url"></label>
                            <label class="inspectorCheck"><input id="builderSeonoindex" type="checkbox"><span>Ask search engines to skip this page</span></label>
                        </details>
                        <details class="builderSettingsGroup">
                            <summary>Site URL and sitemap</summary>
                            <label class="inspectorField"><span>Public site URL</span><input id="builderPublishbase" type="url" placeholder="https://example.com/"></label>
                            <p class="inspectorHint">Set this URL to include canonical links, sitemap.xml and robots.txt in the site ZIP.</p>
                        </details>
                        <details class="builderSettingsGroup">
                            <summary>Integrations</summary>
                            <label class="inspectorField"><span>Google Analytics 4 ID</span><input id="builderPublishga" placeholder="G-XXXXXXXXXX" maxlength="40"></label>
                            <label class="inspectorField"><span>Meta Pixel ID</span><input id="builderPublishpixel" inputmode="numeric" maxlength="32"></label>
                            <label class="inspectorField"><span>Facebook or Messenger URL</span><input id="builderPublishfacebook" type="url"></label>
                            <label class="inspectorField"><span>WhatsApp number</span><input id="builderPublishwhatsapp" type="tel" placeholder="International number"></label>
                            <label class="inspectorField"><span>Hosted live chat URL</span><input id="builderPublishchat" type="url"></label>
                            <p class="inspectorHint">Analytics and Pixel load on the exported site after visitors opt in.</p>
                        </details>
                        <details class="builderSettingsGroup">
                            <summary>Page insights</summary>
                            <dl id="builderDraftMetrics"></dl>
                            <div class="compactToolbar builderPageCommands">
                                <a id="builderLiveInsights" target="_blank" rel="noopener noreferrer" hidden>Live TTFB and cache</a>
                                <a id="builderPageSpeed" target="_blank" rel="noopener noreferrer" hidden>PageSpeed Insights</a>
                            </div>
                            <p class="inspectorHint">Draft totals exclude media bytes. Live checks require a published page.</p>
                        </details>
                        <p id="builderPublishingError" class="inspectorHint" role="status"></p>
                    </section>
                </div>
            </div>
        </aside>
    </div>
    <section id="builderFormInbox" class="drawer" role="dialog" aria-labelledby="builderInboxTitle" hidden>
        <header>
            <h2 id="builderInboxTitle">Form inbox</h2>
            <button type="button" class="iconButton" data-close aria-label="Close form inbox">×</button>
        </header>
        <p class="inspectorHint">Open the deployed site on this host. Enter its folder relative to your workspace or leave blank for the workspace root.</p>
        <form>
            <input type="text" id="inboxFolder" aria-label="Deployed site folder" placeholder="Workspace root" maxlength="2048">
            <select id="inboxFilter" aria-label="Filter submissions"><option value="all">All</option><option value="unread">Unread</option></select>
            <button type="submit" class="primary">Open</button>
        </form>
        <div class="inboxPaging">
            <span id="inboxStatus" role="status"></span>
            <button id="inboxPrev" type="button" aria-label="Previous submissions" disabled>‹</button>
            <button id="inboxNext" type="button" aria-label="Next submissions" disabled>›</button>
        </div>
        <button type="button" id="inboxSignups" disabled>Download newsletter emails (CSV)</button>
        <div id="inboxStorage" class="inboxPaging" hidden>
            <span id="inboxBackend"></span>
            <button type="button" id="inboxEnableSqlite">Use SQLite</button>
            <a id="inboxBackup" download>Download backup</a>
            <label id="inboxRestoreLabel">Restore backup <input id="inboxRestore" type="file" accept=".ndjson"></label>
            <a id="inboxMail" target="_blank" rel="noopener">Open Mail</a>
        </div>
        <div id="inboxEntries"></div>
    </section>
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
    <?php renderStatusBar($builderContext, 'builder'); ?>
    <?php settingsDrawer(); ?>
    <?php renderToast(); ?>
    <script type="module" src="<?= $escape(assetUrl('assets/js/page-builder.js')) ?>"></script>
</body>
</html>
