<?php
declare(strict_types=1);

/** Render the titlebar shared by the file manager, Settings and Server. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$standalonePage = $page ?? '';
$sidebarLabel = $standalonePage ? 'Toggle sidebar' : 'Toggle explorer';
?>
<header class="topbar">
    <button type="button" id="toggleExplorer" aria-label="<?= $sidebarLabel ?>" title="<?= $sidebarLabel ?>"
            aria-controls="<?= $standalonePage ? 'systemSidebar' : 'explorer' ?>" aria-expanded="<?= $standalonePage ? 'true' : 'false' ?>">
        <?= titlebarIcon('panel-left') ?>
    </button>
    <?php require __DIR__ . '/workspaceTabs.php'; ?>
    <?php if (!$standalonePage) { require __DIR__ . '/../../Files/toolbar.php'; } ?>
    <?php if ($standalonePage): ?>
        <h1 class="pageHeading" id="workspacePageHeading"><?= htmlspecialchars($pageTitle) ?></h1>
        <a id="refreshHandler" href="<?= htmlspecialchars($refreshUrl) ?>" title="Refresh" aria-label="Refresh"><?= titlebarIcon('refresh-cw') ?></a>
    <?php else: ?>
        <button type="button" id="refreshHandler" title="Refresh" aria-label="Refresh"><?= titlebarIcon('refresh-cw') ?></button>
    <?php endif ?>
    <?php require __DIR__ . '/../../Auth/profile.php'; ?>
</header>
