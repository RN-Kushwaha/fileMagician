<?php
declare(strict_types=1);

/** Render the authenticated content for one Settings drawer section. */
if (!defined('FM_PUBLIC') || ($_SERVER['HTTP_X_FILEMAGICIAN_VIEW'] ?? '') !== 'workspace') {
    http_response_code(404);
    exit;
}
header('X-FileMagician-View: workspace');
$sections = settingsSections();
$section = $_GET['section'] ?? 'editor';
if (!is_string($section) || !isset($sections[$section])) $section = 'editor';
$hasWorkspace = FileMagician\Storage\Projects::id() !== null || !FileMagician\Storage\Projects::managed();
$database = $section === 'editor' && $hasWorkspace ? FileMagician\Storage\Database::open() : null;
?>
<div class="systemLayout" data-page-title="<?= h($sections[$section]) ?>" data-settings-section="<?= $section ?>">
    <aside class="workspaceSidebar systemNav" id="settingsDrawerSidebar" aria-label="Settings categories">
        <h2>Settings</h2>
        <nav>
            <?php foreach ($sections as $key => $label): ?>
                <a data-settings="<?= $key ?>" href="?settings=<?= $key ?>"
                   <?= $key === $section ? 'aria-current="page"' : '' ?>><?= h($label) ?></a>
            <?php endforeach ?>
        </nav>
    </aside>
    <main id="settings" data-editor-preferences="<?= h(json_encode($database?->preferences())) ?>">
        <section class="settingsContent" data-settings-panel="<?= $section ?>">
            <?php require __DIR__ . '/controls.php'; ?>
            <?php if (!in_array($section, ['workspace', 'backup'], true)): ?>
                <p class="settingsNote"><?= $section === 'editor' && $database ? 'Code editor settings sync through SQLite.' : 'These settings are saved in this browser.' ?></p>
            <?php endif ?>
        </section>
    </main>
</div>
