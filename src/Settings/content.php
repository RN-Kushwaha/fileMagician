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
$database = $section === 'editor' ? FileMagician\Storage\Database::open() : null;
?>
<div class="systemLayout" data-page-title="<?= htmlspecialchars($sections[$section]) ?>" data-settings-section="<?= $section ?>">
    <aside class="workspaceSidebar systemNav" id="settingsDrawerSidebar" aria-label="Settings categories">
        <h2>Settings</h2>
        <nav>
            <?php foreach ($sections as $key => $label): ?>
                <a data-settings="<?= $key ?>" href="?settings=<?= $key ?>"
                   <?= $key === $section ? 'aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?></a>
            <?php endforeach ?>
        </nav>
    </aside>
    <main id="settings" data-editor-preferences="<?= htmlspecialchars(json_encode($database?->preferences())) ?>">
        <section class="settingsContent" data-settings-panel="<?= $section ?>">
            <?php require __DIR__ . '/controls.php'; ?>
            <?php if ($section !== 'workspace'): ?>
                <p class="settingsNote"><?= $section === 'editor' && $database ? 'Code editor settings sync through SQLite.' : 'These settings are saved in this browser.' ?></p>
            <?php endif ?>
        </section>
    </main>
</div>
