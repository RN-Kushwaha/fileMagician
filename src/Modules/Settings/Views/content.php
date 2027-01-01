<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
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
            <?php
            require __DIR__ . '/controls.php';
            if (!in_array($section, ['workspace', 'backup', 'storage', 'backups'], true)):
            ?>
                <p class="settingsNote"><?= $section === 'editor' && $database ? 'Code editor settings sync through SQLite.' : 'These settings are saved in this browser.' ?></p>
            <?php endif ?>
        </section>
    </main>
</div>
