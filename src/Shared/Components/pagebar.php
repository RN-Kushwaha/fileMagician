<?php
declare(strict_types=1);

/** Render common workspace navigation and page-specific titlebar controls. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderPagebar(string $standalonePage = '', string $pageTitle = '', string $refreshUrl = '',
    array $projectReturnParams = [], string $projectsUrl = '', ?string $builderProject = null, string $builderScope = 'account'): void
{
    $isImageEditor = $standalonePage === 'image';
    $isStudio = $isImageEditor || $standalonePage === 'builder';
    $sidebarLabel = match ($standalonePage) {
        'image' => 'Toggle image assets',
        'builder' => 'Toggle page blocks',
        'server', 'database' => 'Toggle sidebar',
        default => 'Toggle explorer',
    };
    $sidebarId = match ($standalonePage) {
        'image', 'builder' => 'tools',
        'server' => 'systemSidebar',
        'database' => 'dbSidebar',
        default => 'explorer',
    };
    ?>
<header class="topbar toolbarControls<?= $isStudio ? ' studioBar' : ($standalonePage === 'database' ? ' databaseTitlebar' : '') ?>">
    <?php if (!in_array($standalonePage, ['projects','mail','releases','assistant'], true)): ?>
    <button type="button" id="toggleExplorer" aria-label="<?= $sidebarLabel ?>" title="<?= $sidebarLabel ?>"
            aria-controls="<?= $sidebarId ?>" aria-expanded="<?= $standalonePage ? 'true' : 'false' ?>">
        <?= titlebarIcon('panel-left') ?>
    </button>
    <?php endif ?>
    <?php renderWorkspaceTabs($standalonePage, $isStudio, $projectReturnParams, $projectsUrl); ?>
    <?php if (!$standalonePage) { renderFileToolbar(); } ?>
    <?php if ($standalonePage === 'database'): ?>
        <?php renderDatabaseViews(); ?>
    <?php elseif ($standalonePage && $standalonePage !== 'builder'): ?>
        <h1 class="pageHeading" id="<?= $isImageEditor ? 'imageName' : 'workspacePageHeading' ?>"><?= h($pageTitle) ?></h1>
    <?php endif ?>
    <?php if ($isImageEditor): ?>
        <?php renderImageToolbar(); ?>
    <?php elseif ($standalonePage === 'builder'): ?>
        <?php builderToolbar($builderProject, $builderScope); ?>
    <?php elseif ($standalonePage): ?>
        <a id="refreshHandler" href="<?= h($refreshUrl) ?>" title="Refresh" aria-label="Refresh"><?= titlebarIcon('refresh-cw') ?></a>
    <?php else: ?>
        <button type="button" id="refreshHandler" title="Refresh" aria-label="Refresh"><?= titlebarIcon('refresh-cw') ?></button>
    <?php endif ?>
    <button type="button" id="settingsHandler" aria-controls="settingsDrawer" aria-expanded="false"
            aria-label="Settings" title="Settings"><?= titlebarIcon('settings') ?></button>
    <?php renderProfile(); ?>
</header>
<?php if (\FileMagician\Core\Storage\StageLocation::id()): ?>
    <div class="stageBanner">Staging · <?= h(\FileMagician\Core\Storage\StageLocation::name()) ?>
        <?php if ($standalonePage !== 'assistant'): ?><a href="<?= h(routeUrl('assistant')) ?>">AI assistant</a><?php endif ?>
        <a href="<?= h(routeUrl('releases', ['workspace'=>\FileMagician\Core\Storage\StageLocation::id()])) ?>">Compare &amp; release</a>
    </div>
<?php endif ?>
<?php renderNotesDrawer(FileMagician\Core\Configuration\Projects::name()); ?>
    <?php
}
