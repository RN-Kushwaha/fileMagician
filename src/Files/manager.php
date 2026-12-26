<?php
declare(strict_types=1);

/**
 * Render the signed-in workspace, file actions, editor panes and side panels. The manager
 * module binds these controls and reads the session CSRF token.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
require __DIR__ . '/../Terminal/provider.php';
try {
    $workspaceRoot = realpath(FileMagician\Storage\State::workspace());
} catch (RuntimeException) {
    $workspaceRoot = false;
}
$projectName = FileMagician\Storage\Projects::name();
$projectSlug = FileMagician\Storage\Projects::slug();
$projectsUrl = routeUrl('projects', $projectSlug === null ? [] : ['from'=>$projectSlug]);
try {
    $approvedProjects = FileMagician\Storage\Projects::all();
} catch (RuntimeException) {
    $approvedProjects = [];
}
$projectMode = FileMagician\Storage\Projects::mode();
$saveMode = match ($projectMode) { 'live'=>'review', 'readonly'=>'readonly', default=>'immediate' };
$draftScope = hash('sha256', FM_PUBLIC . "\0" . ($workspaceRoot ?: '') . "\0" . loginCredentials()['email']);
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead($projectName === null ? 'fileMagician' : $projectName . ' · fileMagician', csrfToken(), sidebar: true); ?>
</head>
<body data-route-config="<?= h(json_encode(routeConfig(), JSON_THROW_ON_ERROR), ENT_QUOTES) ?>" data-route-base="<?= h(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" class="manager" data-editor-preferences="<?= h(json_encode(FileMagician\Storage\Database::open()?->preferences())) ?>" data-shortcut-scope="<?= browserShortcutScope() ?>" data-login-url="<?= h(authUrl()) ?>"
      data-workspace-root="<?= h($workspaceRoot ?: '', ENT_QUOTES) ?>" data-path-separator="<?= DIRECTORY_SEPARATOR ?>"
      data-save-mode="<?= $saveMode ?>" data-project-name="<?= h($projectName ?? '', ENT_QUOTES) ?>" data-draft-scope="<?= $draftScope ?>">
<?php renderPagebar(); ?>

<div class="workspace" id="workspaceFiles">
    <aside class="workspaceSidebar" id="explorer" aria-label="Files">
        <div class="explorerHeader toolbarControls">
            <button type="button" class="projectContext" id="projectContextButton" popovertarget="projectContextMenu"
                title="<?= h($projectName ?? 'Projects') ?>" aria-label="<?= h(($projectName ?? 'Workspace') . ' project menu') ?>">
                <strong><?= h($projectName ?? 'Workspace') ?></strong>
                <i data-lucide="chevron-down"></i>
            </button>
            <div id="projectContextMenu" class="menu" popover aria-label="Project options">
                <?php if ($projectSlug !== null): ?>
                    <p class="projectMenuMode"><span class="projectMode" data-mode="<?= $projectMode ?>"><?= FileMagician\Storage\Projects::modeLabels()[$projectMode] ?></span></p>
                <?php endif ?>
                <?php if ($projectSlug !== null && !FileMagician\Storage\Projects::managed()): ?>
                    <a href="<?= h(routeUrl('projects', ['edit'=>$projectSlug, 'from'=>$projectSlug])) ?>#projectApproval" target="_blank" rel="noopener">Edit project</a>
                <?php endif ?>
                <a href="<?= h($projectsUrl) ?>" target="_blank" rel="noopener">Manage projects</a>
                <?php foreach ($approvedProjects as $approvedProject): ?>
                    <?php if ($approvedProject['slug'] === $projectSlug) continue; ?>
                    <a href="<?= h(routeUrl('manager', ['project'=>$approvedProject['slug']])) ?>" target="_blank" rel="noopener"
                        aria-label="<?= h('Open workspace for ' . $approvedProject['name']) ?>" title="Open in a new tab"><?= h($approvedProject['name']) ?></a>
                <?php endforeach ?>
            </div>
            <div class="explorerTabs toolbarControls" role="tablist" aria-label="Explorer sections">
                <button type="button" id="sidebarExplorer" role="tab" aria-selected="true" aria-controls="explorerContent" aria-label="Explorer" title="Explorer"><?= titlebarIcon('folder-tree') ?></button>
                <button type="button" id="sidebarSource" role="tab" aria-selected="false" aria-controls="sourcePanel" aria-label="Source control" title="Source control" tabindex="-1"><?= titlebarIcon('git-branch') ?></button>
                <button type="button" id="sidebarBookmarks" role="tab" aria-selected="false" aria-controls="bookmarkPanel" aria-label="Bookmarks" title="Bookmarks" tabindex="-1"><?= titlebarIcon('bookmark') ?></button>
            </div>
            <button type="button" id="explorerMore" popovertarget="explorerMoreMenu" title="More file actions" aria-label="More file actions"><i data-lucide="ellipsis"></i></button>
            <div id="explorerMoreMenu" class="menu" popover aria-label="File actions">
                <button id="treeExpand"><i data-lucide="chevrons-up-down"></i>Expand all folders</button>
                <button id="treeCollapse"><i data-lucide="chevrons-down-up"></i>Collapse all folders</button>
                <button type="button" id="recoverDrafts"><i data-lucide="file-clock"></i>Drafts</button>
                <button type="button" id="reviewPublish" <?= $saveMode === 'readonly' ? 'hidden' : '' ?>><i data-lucide="list-checks"></i>Publish queue</button>
                <button type="button" id="workspaceBackup"><i data-lucide="archive-restore"></i>Backup &amp; verify</button>
            </div>
        </div>
        <div class="explorerSearch toolbarControls">
            <label class="search">
                <i data-lucide="search"></i>
                <input type="search" id="searchString" placeholder="Filter files" aria-label="Search files">
            </label>
            <button type="button" id="workspaceSearch" title="Search file contents" aria-label="Search workspace"><i data-lucide="text-search"></i></button>
        </div>
        <div id="fileTree"></div>
        <section id="bookmarkPanel" role="tabpanel" aria-labelledby="sidebarBookmarks" hidden>
            <h2>Bookmarks</h2>
            <div id="sidebarBookmarkList" aria-live="polite"></div>
            <div id="sidebarBookmarkPager"></div>
        </section>
    </aside>
    <?php renderSidebarGrip(); ?>
    <main id="right_panel">
        <section id="fileLoading" aria-label="File preview" hidden></section>
        <div id="tabs" hidden>
            <div class="tabbar">
                <div id="filesTab"></div>
                <button id="new-tab" title="New text file" aria-label="New text file"><i data-lucide="plus"></i></button>
                <div class="editorActions toolbarControls" role="group" aria-label="Editor actions">
                    <button id="togglePreview" hidden></button>
                    <a id="visualEdit" hidden target="_blank" rel="noopener noreferrer" title="Image editor" aria-label="Image editor"><i data-lucide="image"></i></a>
                    <button id="findTab" title="Find (Ctrl+F or Cmd+F)" aria-label="Find"><i data-lucide="search"></i></button>
                    <button id="replaceTab" title="Find and replace" aria-label="Find and replace"><i data-lucide="replace"></i></button>
                    <button id="saveTab" title="Save file (Ctrl+S or Cmd+S)" aria-label="Save file"><i data-lucide="save"></i></button>
                    <output id="editorSaveStatus" aria-live="polite"></output>
                    <button id="tabMenuButton" title="Tab actions" aria-label="Tab actions" aria-controls="tabMenu"><i data-lucide="ellipsis"></i></button>
                </div>
            </div>
            <div id="tabMenu" class="menu" popover="manual" aria-label="Tab actions">
                <div class="menuFields">
                    <label class="tabMenuSetting">Syntax highlighting <select id="editorLanguage" aria-label="Syntax highlighting"></select></label>
                    <label class="tabMenuSetting">Line endings <select id="editorLineEndings" aria-label="Line endings"><option value="unix">LF</option><option value="windows">CRLF</option></select></label>
                </div>
                <button data-tabs="copy-link">Copy link</button>
                <div data-copy-path></div>
                <button data-tabs="duplicate">Duplicate tab</button>
                <button data-tabs="compare">Compare changes</button>
                <button data-tabs="close" class="menuSectionStart">Close tab</button>
                <button data-tabs="others">Close others</button>
                <button data-tabs="left">Close tabs to the left</button>
                <button data-tabs="right">Close tabs to the right</button>
                <button data-tabs="all">Close all</button>
            </div>
            <div id="editingArea"><div id="myTabContent"></div><section id="livePreview" hidden aria-label="Live preview"></section></div>
        </div>
        <section id="uploader" hidden>
            <input type="file" name="files[]" id="upload" hidden multiple>
            <input type="search" id="folderSearch" aria-label="Search this folder" placeholder="Search this folder" hidden>
            <div id="folderBrowser">
                <div id="folderAncestors"></div>
                <div id="fileLists" aria-label="Items in this folder"></div>
            </div>
        </section>
        <section id="imageEditor" hidden>
            <div class="imagePreviewCanvas"><img alt="Selected image" loading="lazy" decoding="async"></div>
        </section>
        <section id="docViewer" hidden></section>
    </main>
    <div id="uploadDrop" hidden><i data-lucide="folder-up"></i><span></span></div>
    <progress id="progress" hidden max="100"></progress>
</div>
<?php settingsDrawer(); ?>
<?php require __DIR__ . '/../Terminal/console.php'; ?>
<?php renderStatusBar(); ?>
<?php renderToast(); ?>
<div id="actions" class="menu" popover="manual"></div>
<div id="folderContext" class="menu" popover="manual" aria-label="Item actions"></div>
<section hidden class="inlinePanel compactFormPanel" id="nameDialog" role="dialog" aria-labelledby="nameTitle">
    <form>
        <h2 id="nameTitle"></h2>
        <label class="compactField"><span data-name-label>Name</span>
            <input id="entryName" required autofocus autocomplete="off">
        </label>
        <div class="toolbar">
            <button type="button" data-close title="Cancel" aria-label="Cancel"><i data-lucide="x"></i></button>
            <button class="primary" title="Save" aria-label="Save"><i data-lucide="check"></i></button>
        </div>
    </form>
</section>
<section class="drawer" id="editorWorkflow" hidden aria-labelledby="editorWorkflowTitle">
    <header><h2 id="editorWorkflowTitle"></h2><button type="button" data-close aria-label="Close editor panel">×</button></header>
    <div class="editorWorkflowBody" id="editorWorkflowBody"></div>
</section>
<section class="drawer" id="splitDiff" hidden aria-labelledby="diffTitle">
    <header>
        <h2 id="diffTitle"></h2>
        <button data-close aria-label="Close comparison"><i data-lucide="x"></i></button>
    </header>
    <div id="diffPanes">
        <strong id="diffOriginal"></strong>
        <div id="diffGrip" class="resizeGrip" role="separator" aria-label="Resize comparison" aria-orientation="vertical" tabindex="0"
             aria-valuemin="20" aria-valuemax="80" aria-valuenow="50" title="Drag to resize, double-click to reset"></div>
        <select id="diffTarget" aria-label="Compare with"></select>
        <div id="diffLeft" tabindex="0" aria-label="Original text"></div>
        <div id="diffRight" tabindex="0" aria-label="Compared text"></div>
    </div>
    <footer><button id="diffPrevious">Previous</button><span id="diffPosition" role="status"></span><button id="diffNext">Next</button></footer>
</section>
<section hidden class="drawer" id="sourcePanel" role="tabpanel" aria-labelledby="sidebarSource">
    <header class="sourceToolbar toolbarControls">
        <h2 id="sourceTitle" title="Source control">Source control</h2>
        <nav class="toolbarControls" aria-label="Source control views">
            <button id="sourceWorking" aria-pressed="true" aria-label="Workspace changes" title="Workspace changes"><i data-lucide="file-diff"></i></button>
            <button id="sourceHistory" aria-pressed="false" aria-label="Checkpoint history" title="Checkpoint history"><i data-lucide="history"></i></button>
        </nav>
        <button data-close title="Close source control" aria-label="Close source control"><i data-lucide="x"></i></button>
    </header>
    <p id="sourceStatus" role="status"></p>
    <form id="checkpointForm" hidden>
        <label><input type="checkbox" id="sourceAll"> Select all changed files</label>
        <div id="sourceChanges"></div>
        <div class="checkpointComposer">
            <label for="checkpointMessage">Checkpoint message</label>
            <textarea id="checkpointMessage" required maxlength="240" rows="2" placeholder="Describe your changes"></textarea>
            <button class="primary" id="checkpointSave" disabled>Save checkpoint</button>
        </div>
    </form>
    <div id="checkpointCompare" hidden>
        <button type="button" id="compareBack">Back to history</button>
        <h3>Compare checkpoints</h3>
        <div class="checkpointPair">
            <label>From<select id="compareFrom"></select></label>
            <label>To<select id="compareTo"></select></label>
        </div>
        <button type="button" id="compareOlder" hidden>Load older checkpoints</button>
    </div>
    <div id="sourceRecords" hidden></div>
    <section id="sourceDiff" aria-live="polite"></section>
</section>
<script type="module" src="<?= h(assetUrl('assets/js/manager.js')) ?>"></script>
</body>
</html>
