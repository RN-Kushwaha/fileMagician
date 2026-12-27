<?php
declare(strict_types=1);

/** Shared folder list used by setup, workspace settings, and project approval. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function folderBrowser(string $rootLabel, bool $switchImmediately): void
{
    ?>
<section id="workspaceFolderBrowser" aria-label="Browse folders in <?= h($rootLabel) ?>" hidden>
    <div class="workspacePickerRow workspacePickerToolbar">
        <button type="button" data-folder-up title="Up one level" aria-label="Up one level"></button>
        <span data-folder-location></span>
        <label class="workspaceHiddenFolders">
            <input type="checkbox" data-show-hidden-folders aria-label="Show hidden folders"> Show hidden
        </label>
    </div>
    <p data-folder-status role="status"></p>
    <ul data-folder-list aria-label="Subfolders"></ul>
    <button type="button" data-use-folder <?= $switchImmediately ? 'class="primary"' : '' ?> disabled><?= $switchImmediately ? 'Save and switch' : 'Use this folder' ?></button>
</section>
    <?php
}
