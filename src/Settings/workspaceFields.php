<?php
declare(strict_types=1);

/** Shared root selection fields for setup and Settings. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$setupPicker = !empty($setup);
$rootLabel = !empty($developmentHome) ? 'Home folder' : 'Site document root';
?>
<div class="workspaceChoice" data-workspace-picker="<?= $setupPicker ? 'setup' : 'settings' ?>"
     data-folder-url="<?= htmlspecialchars($setupPicker ? authUrl() : routeUrl('settings')) ?>" data-root-label="<?= $rootLabel ?>">
    <label for="workspaceMode"<?= $setupPicker ? '' : ' class="visuallyHidden"' ?>>Workspace folder</label>
    <div class="workspacePickerRow workspacePickerControls">
        <select id="workspaceMode" name="workspaceMode">
            <option value="site" <?= $workspaceMode === 'site' ? 'selected' : '' ?>>Site document root</option>
            <?php if (!empty($developmentHome)): ?>
                <option value="home" <?= $workspaceMode === 'home' ? 'selected' : '' ?>>Home folder</option>
            <?php endif ?>
            <option value="folder" <?= $workspaceMode === 'folder' ? 'selected' : '' ?>><?= empty($developmentHome) ? 'Site subfolder' : 'Home subfolder' ?></option>
        </select>
        <button type="button" data-browse-folders aria-expanded="false" aria-controls="workspaceFolderBrowser">Browse folders</button>
    </div>
    <div class="workspaceSubfolder">
        <input type="hidden" name="workspaceFolder" id="workspaceFolder" value="<?= htmlspecialchars($workspaceFolder, ENT_QUOTES | ENT_SUBSTITUTE) ?>">
        <?php if ($setupPicker): ?>
            <output id="workspaceFolderChoice" for="workspaceMode"><?= htmlspecialchars($workspaceFolder ?: 'No folder selected', ENT_QUOTES | ENT_SUBSTITUTE) ?></output>
            <small>Enter the setup code to browse folders.</small>
        <?php endif ?>
        <section id="workspaceFolderBrowser" aria-label="Browse folders in <?= $rootLabel ?>" hidden>
            <div class="workspacePickerRow workspacePickerToolbar">
                <button type="button" data-folder-up title="Up one level" aria-label="Up one level"></button>
                <span data-folder-location></span>
                <label class="workspaceHiddenFolders">
                    <input type="checkbox" data-show-hidden-folders aria-label="Show hidden folders"> Show hidden
                </label>
            </div>
            <p data-folder-status role="status"></p>
            <ul data-folder-list aria-label="Subfolders"></ul>
            <button type="button" data-use-folder <?= $setupPicker ? '' : 'class="primary"' ?> disabled><?= $setupPicker ? 'Use this folder' : 'Save and switch' ?></button>
        </section>
    </div>
</div>
