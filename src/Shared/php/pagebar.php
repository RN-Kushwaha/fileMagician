<?php
declare(strict_types=1);

/** Render common workspace navigation and page-specific titlebar controls. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$standalonePage = $page ?? '';
$isImageEditor = $standalonePage === 'image';
$sidebarLabel = match ($standalonePage) {
    'image' => 'Toggle image assets',
    'server', 'database' => 'Toggle sidebar',
    default => 'Toggle explorer',
};
$sidebarId = match ($standalonePage) {
    'image' => 'tools',
    'server' => 'systemSidebar',
    'database' => 'databaseSidebar',
    default => 'explorer',
};
?>
<header class="topbar<?= $isImageEditor ? ' studioBar' : ($standalonePage === 'database' ? ' databaseTitlebar' : '') ?>">
    <button type="button" id="toggleExplorer" aria-label="<?= $sidebarLabel ?>" title="<?= $sidebarLabel ?>"
            aria-controls="<?= $sidebarId ?>" aria-expanded="<?= $standalonePage ? 'true' : 'false' ?>">
        <?= titlebarIcon('panel-left') ?>
    </button>
    <?php require __DIR__ . '/workspaceTabs.php'; ?>
    <?php if (!$standalonePage) { require __DIR__ . '/../../Files/toolbar.php'; } ?>
    <?php if ($standalonePage === 'database'): ?>
        <?php require __DIR__ . '/../../Database/toolbar.php'; ?>
    <?php elseif ($standalonePage): ?>
        <h1 class="pageHeading" id="<?= $isImageEditor ? 'imageName' : 'workspacePageHeading' ?>"><?= htmlspecialchars($pageTitle) ?></h1>
    <?php endif ?>
    <?php if ($isImageEditor): ?>
        <?php require __DIR__ . '/../../Images/toolbar.php'; ?>
    <?php elseif ($standalonePage): ?>
        <a id="refreshHandler" href="<?= htmlspecialchars($refreshUrl) ?>" title="Refresh" aria-label="Refresh"><?= titlebarIcon('refresh-cw') ?></a>
    <?php else: ?>
        <button type="button" id="refreshHandler" title="Refresh" aria-label="Refresh"><?= titlebarIcon('refresh-cw') ?></button>
    <?php endif ?>
    <?php require __DIR__ . '/../../Auth/profile.php'; ?>
</header>
