<?php
declare(strict_types=1);

use FileMagician\Core\Configuration\Projects;

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

/** The catalog can show a project context without selecting its root for this request. */
function renderProjectSidebar(string $view, array $pageParams, bool $canEdit, ?array $project = null): void
{
    $slug = $project['slug'] ?? Projects::slug();
    $name = $project['name'] ?? Projects::name() ?? 'Default workspace';
    $mode = $project === null ? Projects::mode() : Projects::effectiveMode($project);
    $canEditProject = $canEdit && $slug !== null;
    $canStage = $mode !== 'readonly' && ($slug !== null || !Projects::managed());
    $workspace = $slug === null ? [] : ['project'=>$slug];
    ?>
    <aside class="workspaceSidebar systemNav" id="systemSidebar" aria-label="Project sections">
        <nav class="sectionNav projectNav" aria-label="Projects">
            <h2 id="projectCatalogGroup">Projects</h2>
            <div id="projectCatalogLinks" role="group" aria-labelledby="projectCatalogGroup">
                <a href="<?= h(routeUrl('projects', $pageParams)) ?>" <?= $view === 'catalog' ? 'aria-current="page"' : '' ?>><?= titlebarIcon('folders') ?>Approved projects</a>
                <?php if ($canEdit): ?>
                    <a data-create-project href="<?= h(routeUrl('projects', ['view'=>'new'] + $pageParams)) ?>" <?= $view === 'new' ? 'aria-current="page"' : '' ?>><?= titlebarIcon('plus') ?>New project</a>
                <?php endif ?>
            </div>
            <?php if ($canEditProject || $canStage): ?>
                <h2 id="projectContextGroup"><?= h($name) ?></h2>
                <div id="projectContextLinks" role="group" aria-labelledby="projectContextGroup">
                    <?php if ($canEditProject): ?>
                        <a href="<?= h(routeUrl('projects', ['edit'=>$slug] + $pageParams)) ?>" <?= $view === 'edit' ? 'aria-current="page"' : '' ?>><?= titlebarIcon('edit') ?>Edit project</a>
                    <?php endif ?>
                    <?php if ($canStage): ?>
                        <a href="<?= h(routeUrl('releases', $workspace)) ?>" <?= $view === 'releases' ? 'aria-current="page"' : '' ?>><?= titlebarIcon('git-branch') ?>Staging &amp; releases</a>
                    <?php endif ?>
                </div>
            <?php endif ?>
            <?php if ($view === 'releases'): ?>
                <h2 id="projectStagesGroup" hidden>Staging workspaces</h2>
                <div id="stageList" role="group" aria-labelledby="projectStagesGroup"></div>
            <?php endif ?>
        </nav>
    </aside>
    <?php
    renderSidebarGrip();
}
