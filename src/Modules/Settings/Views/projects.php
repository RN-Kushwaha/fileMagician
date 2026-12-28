<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead('Projects · fileMagician', csrfToken(), touchIcon: false); ?>
</head>
<body class="systemPage" data-page="projects" data-route-config="<?= $escape(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= $escape(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" data-login-url="<?= $escape(authUrl()) ?>">
    <?php renderPagebar($page, $pageTitle, $refreshUrl, $projectReturnParams, $projectsUrl); ?>
    <main class="projectsMain">
        <?php if ($projectReturnParams): ?>
            <a class="projectsBack" href="<?= $escape(routeUrl('manager', $projectReturnParams)) ?>">← Back to workspace</a>
        <?php endif ?>
        <?php if ($hasDefaultWorkspace): ?>
            <a class="projectReleases" href="<?= $escape(routeUrl('releases')) ?>">Default workspace releases</a>
            <a class="projectsBack" href="<?= $escape(routeUrl('manager')) ?>"><?= $projectReturnParams ? 'Default workspace' : '← Back to workspace' ?></a>
        <?php endif ?>
        <?php if ($projectError !== ''): ?><p role="alert"><?= $escape($projectError) ?></p><?php endif ?>
        <div class="projectsLayout">
            <section class="projectsCatalog" aria-labelledby="projectsCatalogTitle">
                <h2 id="projectsCatalogTitle">Approved projects</h2>
                <?php if ($projects): ?>
                    <ul class="projectList" aria-label="Approved projects">
                        <?php foreach ($projects as $id => $project): ?>
                            <li>
                                <div class="projectIdentity">
                                    <strong><?= $escape($project['name']) ?></strong>
                                    <code><?= $escape($project['root']) ?></code>
                                    <div class="projectLaunch">
                                        <a class="primary" href="<?= $escape(routeUrl('manager', ['project'=>$project['slug']])) ?>" target="_blank" rel="noopener"
                                            aria-label="<?= $escape('Open workspace for ' . $project['name']) ?>" title="Opens in a new tab">Open workspace</a>
                                        <?php if (\FileMagician\Core\Configuration\Projects::effectiveMode($project) !== 'readonly'): ?>
                                            <a href="<?= $escape(routeUrl('releases', ['project'=>$project['slug']])) ?>">Staging &amp; releases</a>
                                        <?php endif ?>
                                        <a href="<?= $escape(routeUrl('database', ['project'=>$project['slug']])) ?>" target="_blank" rel="noopener"
                                            aria-label="<?= $escape('Open database for ' . $project['name']) ?>" title="Opens in a new tab">Database</a>
                                    </div>
                                </div>
                                <div class="projectRowActions">
                                    <small class="projectMode" data-mode="<?= $escape(\FileMagician\Core\Configuration\Projects::effectiveMode($project)) ?>"><?= $escape(\FileMagician\Core\Configuration\Projects::modeLabels()[\FileMagician\Core\Configuration\Projects::effectiveMode($project)]) ?></small>
                                    <?php if ($projectBoundary !== null): ?>
                                        <div class="projectActions">
                                            <a href="<?= $escape(routeUrl('projects', ['edit'=>$project['slug']] + $projectPageParams)) ?>#projectApproval"
                                                aria-label="<?= $escape('Edit ' . $project['name']) ?>">Edit</a>
                                            <details>
                                                <summary>Remove</summary>
                                                <form method="post" action="<?= $escape($projectsUrl) ?>">
                                                    <input type="hidden" name="csrf" value="<?= $escape(csrfToken()) ?>">
                                                    <input type="hidden" name="id" value="<?= $escape($id) ?>">
                                                    <p>The project’s files stay on disk.</p>
                                                    <button type="submit" name="action" value="remove">Remove <?= $escape($project['name']) ?></button>
                                                </form>
                                            </details>
                                        </div>
                                    <?php endif ?>
                                </div>
                            </li>
                        <?php endforeach ?>
                    </ul>
                    <p class="projectsNote">To edit an image, open it in the workspace and choose <strong>Edit image</strong>.</p>
                <?php elseif ($projectError === ''): ?>
                    <div class="projectsEmpty"><strong>No approved projects yet.</strong>
                        <?php if ($projectBoundary !== null): ?><p>Add an existing folder to open it as a project.</p><?php endif ?>
                    </div>
                <?php endif ?>
                <?php if (\FileMagician\Core\Configuration\Projects::managed() && $projectError === ''): ?><p class="projectsNote">Projects are managed by the server configuration.</p><?php endif ?>
            </section>
            <?php if ($projectBoundary !== null):
                $rootLabel = 'Approval folder';
                $switchImmediately = false;
                ?>
                <form id="projectApproval" class="projectAdd" method="post" action="<?= $escape($projectsUrl) ?>"
                    data-workspace-picker="project" data-folder-url="<?= $escape($projectsUrl) ?>" data-root-label="<?= $rootLabel ?>">
                    <input type="hidden" name="csrf" value="<?= $escape(csrfToken()) ?>">
                    <h2><?= $editing ? 'Edit project' : 'New project' ?></h2>
                    <?php if ($editing): ?>
                        <input type="hidden" name="id" value="<?= $escape($editId) ?>">
                        <input type="hidden" name="revision" value="<?= $escape($editRevision) ?>">
                    <?php endif ?>
                    <label>Project name <input name="name" maxlength="80" required value="<?= $escape($projectName) ?>"></label>
                    <label>Project mode
                        <select name="mode" aria-describedby="projectModeHelp">
                            <?php foreach (\FileMagician\Core\Configuration\Projects::modeLabels() as $value => $label): ?>
                                <option value="<?= $escape($value) ?>" <?= $projectMode === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                            <?php endforeach ?>
                        </select>
                    </label>
                    <small id="projectModeHelp">Modes control fileMagician actions. Published PHP runs with the permissions assigned by your host.</small>
                    <label>Folder path
                        <input id="workspaceFolder" name="folder" maxlength="2048" spellcheck="false" required aria-describedby="projectFolderHelp"
                            placeholder="sites/example" value="<?= $escape($projectFolder) ?>">
                    </label>
                    <small id="projectFolderHelp">
                        Use a path relative to <code><?= $escape($projectBoundary) ?></code>.
                        <?php if ($editing): ?>Save your work in open tabs before changing the folder.<?php endif ?>
                    </small>
                    <button type="button" data-browse-folders aria-expanded="false" aria-controls="workspaceFolderBrowser">Browse folders</button>
                    <?php folderBrowser($rootLabel, $switchImmediately); ?>
                    <div class="projectActions">
                        <button class="primary" type="submit" name="action" value="<?= $editing ? 'update' : 'add' ?>"><?= $editing ? 'Save changes' : 'Add project' ?></button>
                        <?php if ($editing): ?><a href="<?= $escape($projectsUrl) ?>">Cancel</a><?php endif ?>
                    </div>
                </form>
            <?php endif ?>
        </div>
    </main>
    <?php
    renderStatusBar(count($projects) === 1 ? '1 project' : count($projects) . ' projects', $page);
    settingsDrawer();
    renderToast();
    ?>
    <script type="module" src="<?= $escape(assetUrl('assets/js/system.js')) ?>"></script>
</body>
</html>
