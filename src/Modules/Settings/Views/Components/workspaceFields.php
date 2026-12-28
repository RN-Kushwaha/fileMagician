<?php
declare(strict_types=1);

/** Shared root selection fields for setup and Settings. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function workspaceFields(string $workspaceMode, string $workspaceFolder, bool $setupPicker = false,
    ?string $developmentHome = null, ?string $setupCodeLocation = null): void
{
    $rootLabel = !empty($developmentHome) ? 'Home folder' : 'Site document root';
    ?>
<div class="workspaceChoice" data-workspace-picker="<?= $setupPicker ? 'setup' : 'settings' ?>"
     data-folder-url="<?= h($setupPicker ? authUrl() : routeUrl('settings')) ?>" data-root-label="<?= $rootLabel ?>">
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
        <input type="hidden" name="workspaceFolder" id="workspaceFolder" value="<?= h($workspaceFolder, ENT_QUOTES | ENT_SUBSTITUTE) ?>">
        <?php if ($setupPicker): ?>
            <output id="workspaceFolderChoice" for="workspaceMode"><?= h($workspaceFolder ?: 'No folder selected', ENT_QUOTES | ENT_SUBSTITUTE) ?></output>
            <?php if (isset($setupCodeLocation)): ?><small>Enter the setup code to browse folders.</small><?php endif ?>
        <?php
        endif;
        folderBrowser($rootLabel, switchImmediately: !$setupPicker);
        ?>
    </div>
</div>
    <?php
}
