<?php
declare(strict_types=1);

/** Render controls for the requested settings section. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

if ($section === 'storage'):
    require __DIR__ . '/storage.php';
elseif ($section === 'backups'): ?>
    <?php if (!$hasWorkspace || \FileMagician\Core\Configuration\Projects::mode()==='readonly'): ?>
        <p>Open a writable workspace to manage database backups.</p>
    <?php else: ?>
        <div id="databaseBackups" class="storageOverview">
            <section class="storageCard storageUsage">
                <h3>Backup and recovery</h3>
                <label>Connection <select id="backupConnection" disabled></select></label>
                <p role="status">Loading backup profiles…</p>
            </section>
            <div class="storageUsage" data-backup-panel></div>
        </div>
    <?php endif ?>
<?php elseif ($section === 'updates'): ?>
    <div class="options">
        <label><input type="checkbox" id="dailyUpdates" checked> Check for updates daily</label>
        <p>When you open the workspace, your server checks GitHub for new fileMagician releases if the last check was at least 24 hours ago.</p>
        <p>Use the arrow beside the version to check manually. On supported installations, choose <strong>Install update</strong>. Your server downloads and verifies the signed release, backs up the app and installs the update. Daily checks never install anything.</p>
    </div>
<?php elseif ($section === 'backup'):
    $account = loginCredentials();
    $environmentManaged = usesEnvAccount();
    $recent = ($_SESSION['started'] ?? 0) >= time() - 300;
    $error = null;
    $remaining = count($account['backupCodes'] ?? []);
    backupCodeControls(error: $error, environmentManaged: $environmentManaged, remaining: $remaining, recent: $recent, account: $account);
elseif ($section === 'workspace' && !$hasWorkspace): ?>
    <p>Open a project to view its workspace folder.</p>
<?php elseif ($section === 'workspace'):
    $currentWorkspace = \FileMagician\Core\Storage\State::workspace();
    $canChooseWorkspace = \FileMagician\Core\Storage\State::canChooseWorkspace();
    ?>
    <p>Current folder <code><?= h($currentWorkspace) ?></code></p>
    <?php if (\FileMagician\Core\Configuration\Projects::id() !== null): ?>
        <p><a href="<?= h(routeUrl('projects', ['from'=>\FileMagician\Core\Configuration\Projects::slug()])) ?>" target="_blank" rel="noopener">Manage projects</a></p>
    <?php elseif ($canChooseWorkspace):
        $sitePath = \FileMagician\Core\Storage\State::siteRoot();
        $developmentHome = \FileMagician\Core\Storage\State::developmentHome();
        $pickerRoot = $developmentHome ?? $sitePath;
        $workspaceFolder = str_starts_with($currentWorkspace, $pickerRoot . '/')
            ? substr($currentWorkspace, strlen($pickerRoot) + 1) : '';
        $workspaceMode = match (true) {
            $currentWorkspace === $sitePath => 'site',
            $workspaceFolder !== '' => 'folder',
            $developmentHome !== null => 'home',
            default => 'site',
        };
        ?>
        <form id="workspaceSettings" class="options" inert>
            <?php workspaceFields($workspaceMode, $workspaceFolder, developmentHome: $developmentHome); ?>
            <button type="submit" class="primary">Save and switch</button>
            <p role="status" id="workspaceSettingsStatus" hidden></p>
        </form>
    <?php else: ?>
        <p>The workspace folder is managed by the server configuration.</p>
    <?php endif ?>
<?php elseif ($section === 'appearance'): ?>
<div class="options">
    <label for="appearanceMode">Color mode</label>
    <select id="appearanceMode">
        <option value="light">Light</option>
        <option value="dark">Dark</option>
    </select>
    <span id="appearanceSkinLabel">Theme skin</span>
    <div id="appearanceSwatches" role="group" aria-labelledby="appearanceSkinLabel"></div>
    <label for="appearanceFolderView">File browser view</label>
    <select id="appearanceFolderView" data-folder-preference="folderView">
        <option value="list">List</option>
        <option value="grid">Grid</option>
        <option value="columns">Columns</option>
    </select>
    <label><input type="checkbox" data-folder-preference="folderHidden"> Show hidden files</label>
</div>
<?php elseif ($section === 'datetime'): ?>
<div class="options">
    <label for="dateFormat">Date format</label>
    <select id="dateFormat" data-pref="datetime.dateFormat">
        <option value="ymd">YYYY-MM-DD — 2024-11-22</option>
        <option value="ymd-slash">YYYY/MM/DD — 2024/11/22</option>
        <option value="dmy">DD/MM/YYYY — 22/11/2024</option>
        <option value="dmy-dash">DD-MM-YYYY — 22-11-2024</option>
        <option value="dmy-dot">DD.MM.YYYY — 22.11.2024</option>
        <option value="mdy">MM/DD/YYYY — 11/22/2024</option>
        <option value="mdy-dash">MM-DD-YYYY — 11-22-2024</option>
        <option value="dmy-short">DD MMM YYYY — 22 Nov 2024</option>
        <option value="mdy-short">MMM DD, YYYY — Nov 22, 2024</option>
        <option value="dmy-long">DD MMMM YYYY — 22 November 2024</option>
        <option value="mdy-long">MMMM DD, YYYY — November 22, 2024</option>
        <option value="locale">Browser locale</option>
    </select>
    <label for="timeFormat">Time format</label>
    <select id="timeFormat" data-pref="datetime.timeFormat">
        <option value="24">24-hour — 16:07:08</option>
        <option value="12">12-hour — 04:07:08 pm</option>
    </select>
    <p>Dates use your browser’s time zone. Server time is shown in the server’s configured time zone.</p>
    <p>Example: <output id="dateTimeExample"></output></p>
</div>
<?php elseif ($section === 'editor'): ?>
<div class="options">
        <label for="theme">Theme</label>
        <select id="theme">
            <option value="auto">Match application</option>
            <option value="eclipse">Eclipse</option>
            <option value="monokai">Monokai</option>
            <option value="textmate">TextMate</option>
        </select>
        <label for="font_size">Font size</label>
        <select id="font_size">
            <?php foreach ([10,11,12,13,14,15,16,17,18,20,22,25,30] as $size): ?>
                <option><?= $size ?>px</option>
            <?php endforeach ?>
        </select>
        <label for="soft_tab_size">Tab width</label>
        <input type="number" min="1" max="16" id="soft_tab_size">
        <?php foreach (['wrap_text'=>'Wrap text','soft_tab'=>'Use soft tabs','show_invisible'=>'Show invisible characters',
            'show_gutter'=>'Show line numbers','show_indent'=>'Show indent guides'] as $option => $label): ?>
            <label><input type="checkbox" id="<?= $option ?>"> <?= $label ?></label>
        <?php endforeach ?>
    </div>
<?php elseif ($section === 'image'): ?>
<div class="options">
            <label><input type="checkbox" data-pref="image.openTools" checked> Open image tools on desktop</label>
            <label for="imageZoomSetting">Initial canvas zoom</label><select id="imageZoomSetting" data-pref="image.zoom"><option value="fit">Fit image</option><option value="100">100%</option></select>
        </div>
<?php elseif ($section === 'markdown'): ?>
<div class="options">
            <label><input type="checkbox" data-pref="markdown.preview" checked> Show preview when opening Markdown</label>
        </div>
<?php elseif ($section === 'json'): ?>
<div class="options">
            <label><input type="checkbox" data-pref="json.preview" checked> Show formatted JSON when opening a file</label>
            <label for="jsonIndent">Indentation</label><select id="jsonIndent" data-pref="json.indent"><option value="2">2 spaces</option><option value="4">4 spaces</option></select>
        </div>
<?php elseif ($section === 'source'): ?>
<div class="options">
            <label><input type="checkbox" data-pref="source.history"> Open checkpoint history by default</label>
        </div>
<?php elseif ($section === 'shortcuts'): ?>
<div class="shortcutHeader">
    <label for="shortcutFilter">Search shortcuts</label>
    <input type="search" id="shortcutFilter" placeholder="Search actions" autocomplete="off">
    <div class="shortcutHelp">
        <button type="button" id="shortcutHelp" aria-label="About keyboard shortcuts" aria-describedby="shortcutHelpText" aria-expanded="false"><i data-lucide="info"></i></button>
        <div id="shortcutHelpText" class="shortcutHelpText" role="tooltip">Choose Change and press a key combination. Use Disable or Reset to manage bindings. Some browser or operating system shortcuts cannot be captured; try another combination if one does not work. Image tool keys work outside text fields.</div>
    </div>
</div>
<div class="shortcutCategories" role="tablist" aria-label="Shortcut categories">
    <button type="button" role="tab" id="shortcutTabAll" data-shortcut-scope="all" aria-controls="shortcutSettings" aria-selected="true">All</button>
    <button type="button" role="tab" id="shortcutTabWorkspace" data-shortcut-scope="workspace" aria-controls="shortcutSettings" aria-selected="false" tabindex="-1">Workspace</button>
    <button type="button" role="tab" id="shortcutTabEditor" data-shortcut-scope="editor" aria-controls="shortcutSettings" aria-selected="false" tabindex="-1">Code editor</button>
    <button type="button" role="tab" id="shortcutTabImage" data-shortcut-scope="image" aria-controls="shortcutSettings" aria-selected="false" tabindex="-1">Image editor</button>
</div>
<div id="shortcutSettings" class="shortcutList" role="tabpanel" aria-labelledby="shortcutTabAll"></div>
<p id="shortcutMessage" role="status" aria-live="polite"></p>
<button type="button" id="shortcutResetAll">Reset all shortcuts</button>
<?php endif ?>
