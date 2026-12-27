<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderWorkspaceTabs(string $standalonePage, bool $isStudio, array $projectReturnParams, string $projectsUrl): void
{
    $workspaceTarget = $isStudio ? 'target="_blank" rel="noopener"' : '';
    $projectFrom = FileMagician\Core\Configuration\Projects::slug();
    $workspaceRouteParams = $standalonePage === 'projects' ? $projectReturnParams : [];
    $projectsLink = $standalonePage === 'projects' ? $projectsUrl : routeUrl('projects', $projectFrom === null ? [] : ['from'=>$projectFrom]);
    $hasWorkspace = $projectFrom !== null || $workspaceRouteParams || !FileMagician\Core\Configuration\Projects::managed();
    $workspaceLink = static fn(string $route, array $params = []): string =>
        h($hasWorkspace ? routeUrl($route, $params + $workspaceRouteParams) : $projectsLink);
    ?>
<nav class="sidebarTabs toolbarControls" aria-label="Workspace tools">
    <?php if ($standalonePage): ?>
        <a id="sidebarExplorer" href="<?= $workspaceLink('manager') ?>" <?= $workspaceTarget ?>
           aria-label="Explorer" title="Explorer"><?= titlebarIcon('folder-tree') ?></a>
    <?php else: ?>
        <button type="button" id="sidebarWorkspace" aria-current="page" aria-label="Explorer" title="Explorer"><?= titlebarIcon('folder-tree') ?></button>
    <?php endif ?>
    <a id="sidebarImageEditor" href="<?= $workspaceLink('imageNew') ?>"
       <?= $standalonePage === 'image' ? 'aria-current="page"' : 'target="_blank" rel="noopener"' ?>
       aria-label="<?= $standalonePage === 'image' ? 'Image editor' : 'Image editor (opens in a new tab)' ?>" title="Image editor"><?= titlebarIcon('image') ?></a>
    <button type="button" id="sidebarNotes" aria-expanded="false" aria-label="Notes" title="Notes" aria-controls="notesPanel"><?= titlebarIcon('notebook') ?></button>
    <a id="sidebarBuilder" href="<?= h(routeUrl('builder', $projectFrom === null ? ['scope'=>'account'] : [])) ?>"
       <?= $standalonePage === 'builder' ? 'aria-current="page"' : 'target="_blank" rel="noopener"' ?>
       aria-label="<?= $standalonePage === 'builder' ? 'Page builder' : 'Page builder (opens in a new tab)' ?>" title="Page builder"><?= titlebarIcon('layout-template') ?></a>
    <a id="sidebarMail" href="<?= $workspaceLink('mail') ?>"
       <?= $standalonePage === 'mail' ? 'aria-current="page"' : 'target="_blank" rel="noopener"' ?> aria-label="Mail" title="Mail"><?= titlebarIcon('mail') ?></a>
    <a id="sidebarDatabase" href="<?= $workspaceLink('database') ?>"
       <?= $standalonePage === 'database' ? 'aria-current="page"' : 'target="_blank" rel="noopener"' ?> aria-label="Database" title="Database"><?= titlebarIcon('database') ?></a>
    <a id="sidebarProjects" href="<?= h($projectsLink) ?>"
       <?= $standalonePage === 'projects' ? 'aria-current="page"' : 'target="_blank" rel="noopener"' ?> aria-label="Projects" title="Projects"><?= titlebarIcon('folders') ?></a>
    <a id="sidebarServer" href="<?= $workspaceLink('server') ?>"
       <?= $standalonePage === 'server' ? 'aria-current="page"' : 'target="_blank" rel="noopener"' ?> aria-label="Server" title="Server"><?= titlebarIcon('server') ?></a>
    <?php if ($standalonePage): ?>
        <a id="consoleButton" href="<?= $workspaceLink('manager', ['panel'=>'terminal']) ?>" <?= $workspaceTarget ?> aria-label="Terminal" title="Terminal"><?= titlebarIcon('terminal') ?></a>
    <?php else: ?>
        <button type="button" id="consoleButton" title="Terminal" aria-label="Terminal" aria-expanded="false" aria-controls="console"><?= titlebarIcon('terminal') ?></button>
    <?php endif ?>
</nav>
    <?php
}
