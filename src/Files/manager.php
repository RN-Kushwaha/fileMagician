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
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= csrfToken() ?>">
    <title>fileMagician</title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars(publicAssetUrl('favicon-32x32.png')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= htmlspecialchars(publicAssetUrl('apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(publicAssetUrl('assets/css/style.css')) ?>">
    <script src="<?= htmlspecialchars(publicAssetUrl('assets/js/sidebar-width.js')) ?>"></script>
</head>
<body data-route-config="<?= htmlspecialchars(json_encode(routeConfig(), JSON_THROW_ON_ERROR), ENT_QUOTES) ?>" data-route-base="<?= htmlspecialchars(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" class="manager" data-editor-preferences="<?= htmlspecialchars(json_encode(FileMagician\Storage\Database::open()?->preferences())) ?>" data-shortcut-scope="<?= browserShortcutScope() ?>" data-login-url="<?= htmlspecialchars(authUrl()) ?>"
      data-workspace-root="<?= htmlspecialchars($workspaceRoot ?: '', ENT_QUOTES) ?>" data-path-separator="<?= DIRECTORY_SEPARATOR ?>">
<?php require __DIR__ . '/../Shared/php/pagebar.php'; ?>

<div class="workspace" id="workspaceFiles">
    <aside class="workspaceSidebar" id="explorer" aria-label="Files">
        <div class="explorerHeader"><h2>Explorer</h2>
            <button id="treeNewFile" title="New file" aria-label="New file"><i data-lucide="file-plus-2"></i></button>
            <button id="treeNewFolder" title="New folder" aria-label="New folder"><i data-lucide="folder-plus"></i></button>
            <button id="treeExpand" title="Expand all folders" aria-label="Expand all folders"><i data-lucide="chevrons-up-down"></i></button>
            <button id="treeCollapse" title="Collapse all folders" aria-label="Collapse all folders"><i data-lucide="chevrons-down-up"></i></button>
        </div>
        <label class="search">
            <i data-lucide="search"></i>
            <input type="search" id="searchString" placeholder="Search files" aria-label="Search files">
        </label>
        <div id="fileTree"></div>
        <section id="bookmarkPanel" role="tabpanel" aria-labelledby="sidebarBookmarks" hidden>
            <h2>Bookmarks</h2>
            <div id="sidebarBookmarkList" aria-live="polite"></div>
            <div id="sidebarBookmarkPager"></div>
        </section>
    </aside>
    <?php require __DIR__ . '/../Shared/php/sidebarGrip.php'; ?>
    <main id="right_panel">
        <section id="fileLoading" aria-label="File preview" hidden></section>
        <div id="tabs" hidden>
            <div class="tabbar">
                <div id="filesTab"></div>
                <button id="new-tab" title="New text file" aria-label="New text file"><i data-lucide="plus"></i></button>
                <div class="editorActions" role="group" aria-label="Editor actions">
                    <button id="togglePreview" hidden></button>
                    <a id="visualEdit" hidden target="_blank" rel="noopener noreferrer" title="Image editor" aria-label="Image editor"><i data-lucide="image"></i></a>
                    <button id="findTab" title="Find (Ctrl+F or Cmd+F)" aria-label="Find"><i data-lucide="search"></i></button>
                    <button id="replaceTab" title="Find and replace" aria-label="Find and replace"><i data-lucide="replace"></i></button>
                    <button id="saveTab" title="Save file (Ctrl+S or Cmd+S)" aria-label="Save file"><i data-lucide="save"></i></button>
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
<?php require __DIR__ . '/../Settings/drawer.php'; ?>
<?php require __DIR__ . '/../Terminal/console.php'; ?>
<?php require __DIR__ . '/../Shared/php/statusBar.php'; ?>
<?php require __DIR__ . '/../Shared/php/toast.php'; ?>
<div id="actions" class="menu" popover="manual"></div>
<div id="folderContext" class="menu" popover="manual" aria-label="Item actions"></div>
<section hidden class="inlinePanel" id="nameDialog" aria-labelledby="nameTitle">
    <form>
        <h2 id="nameTitle"></h2>
        <input id="entryName" aria-label="Name" required autofocus autocomplete="off">
        <div class="toolbar">
            <button type="button" data-close title="Cancel" aria-label="Cancel"><i data-lucide="x"></i></button>
            <button class="primary" title="Save" aria-label="Save"><i data-lucide="check"></i></button>
        </div>
    </form>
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
<section hidden class="drawer" id="sourcePanel" aria-labelledby="sourceTitle">
    <header class="sourceToolbar">
        <h2 id="sourceTitle" title="Source control">Source control</h2>
        <nav aria-label="Source control views">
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
<script type="module" src="<?= htmlspecialchars(publicAssetUrl('assets/js/manager.js')) ?>"></script>
</body>
</html>
