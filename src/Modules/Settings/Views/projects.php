<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead(($editing ? 'Edit project' : ($creating ? 'New project' : 'Projects')) . ' · fileMagician', csrfToken(), sidebar: true); ?>
</head>
<body class="systemPage" data-page="projects" data-route-config="<?= $escape(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= $escape(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" data-login-url="<?= $escape(authUrl()) ?>">
    <?php renderPagebar($page, $pageTitle, $refreshUrl, $projectReturnParams, $projectsUrl,
        pageActions: $showForm || $projectBoundary === null ? null : static function () use ($newProjectUrl) { ?>
            <a class="iconButton" href="<?= h($newProjectUrl) ?>" title="New project" aria-label="New project"><?= titlebarIcon('plus') ?></a>
        <?php }); ?>
    <div class="systemLayout">
    <?php renderProjectSidebar($showForm ? ($editing ? 'edit' : 'new') : 'catalog', $projectPageParams, $projectBoundary !== null, $activeProject); ?>
    <main class="projectsMain">
        <?php if ($projectError !== ''): ?><p role="alert"><?= $escape($projectError) ?></p><?php endif ?>
        <?php if (!$showForm): ?>
            <section class="projectsCatalog" aria-labelledby="workspacePageHeading">
                <?php if ($projects): ?>
                    <div id="projectList" class="projectList"><table aria-label="Approved projects"><tbody>
                        <?php foreach ($projects as $id => $project):
                            $name = $project['name'];
                            $mode = \FileMagician\Core\Configuration\Projects::effectiveMode($project);
                            $target = ['project'=>$project['slug']];
                            $path = $project['root'];
                            if ($projectBoundary !== null && str_starts_with($path, $projectBoundary . '/')) {
                                $path = './' . substr($path, strlen($projectBoundary) + 1);
                            }
                            ?>
                            <tr class="projectLaunch">
                                <td><div class="toolbar">
                                    <a class="projectName" href="<?= $escape(routeUrl('manager', $target)) ?>" target="_blank" rel="noopener"
                                        aria-label="<?= $escape('Open workspace for ' . $name) ?>" title="Open workspace in a new tab"><?= titlebarIcon('folders') ?><strong><?= $escape($name) ?></strong></a>
                                    <?php if ($projectBoundary !== null): ?>
                                        <a class="projectEdit compactButton" href="<?= $escape(routeUrl('projects', ['edit'=>$project['slug']] + $projectPageParams)) ?>"
                                            aria-label="<?= $escape('Edit ' . $name) ?>" title="Edit project"><?= titlebarIcon('edit') ?>Edit</a>
                                    <?php endif ?>
                                </div></td>
                                <td><span class="projectMode" data-mode="<?= $mode ?>"><?= \FileMagician\Core\Configuration\Projects::modeLabels()[$mode] ?></span></td>
                                <td><div class="projectPath">
                                    <code title="<?= $escape($project['root']) ?>"><?= $escape($path) ?></code>
                                    <button type="button" class="iconButton" title="Copy full path" aria-label="<?= $escape('Copy full path for ' . $name) ?>"><?= titlebarIcon('copy') ?></button>
                                </div></td>
                                <td><div class="compactToolbar">
                                    <?php if ($mode !== 'readonly'): ?>
                                        <a class="iconButton" href="<?= $escape(routeUrl('releases', $target)) ?>"
                                            aria-label="<?= $escape('Staging & releases for ' . $name) ?>" title="Staging &amp; releases"><?= titlebarIcon('git-branch') ?></a>
                                    <?php endif ?>
                                    <a class="iconButton" href="<?= $escape(routeUrl('database', $target)) ?>" target="_blank" rel="noopener"
                                        aria-label="<?= $escape('Open database for ' . $name) ?>" title="Open database in a new tab"><?= titlebarIcon('database') ?></a>
                                    <?php if ($projectBoundary !== null): ?>
                                        <form method="post" action="<?= $escape($projectsUrl) ?>">
                                            <input type="hidden" name="csrf" value="<?= $escape(csrfToken()) ?>">
                                            <input type="hidden" name="id" value="<?= $escape($id) ?>">
                                            <input type="hidden" name="action" value="remove">
                                            <button type="button" class="iconButton danger" title="Remove project" aria-label="<?= $escape('Remove ' . $name) ?>"
                                                data-remove-project="<?= $escape($name) ?>"><?= titlebarIcon('trash') ?></button>
                                        </form>
                                    <?php endif ?>
                                </div></td>
                            </tr>
                        <?php endforeach ?>
                    </tbody></table></div>
                <?php elseif ($projectError === ''): ?>
                    <div class="projectsEmpty">
                        <?= titlebarIcon('folders') ?>
                        <h2>No approved projects yet</h2>
                        <?php if ($projectBoundary !== null): ?>
                            <p>Connect an existing folder to open it as a workspace. Your files stay in place.</p>
                            <a class="primary" href="<?= $escape($newProjectUrl) ?>"><?= titlebarIcon('plus') ?>New project</a>
                        <?php endif ?>
                    </div>
                <?php endif ?>
                <?php if (\FileMagician\Core\Configuration\Projects::managed() && $projectError === ''): ?><p class="projectsNote">Projects are managed by the server configuration.</p><?php endif ?>
            </section>
        <?php else: ?>
            <div class="settingsContent">
                <form id="projectApproval" class="options" method="post" action="<?= $escape($refreshUrl) ?>"
                    data-workspace-picker="project" data-folder-url="<?= $escape($projectsUrl) ?>" data-root-label="Approval folder">
                    <input type="hidden" name="csrf" value="<?= $escape(csrfToken()) ?>">
                    <?php if ($editing): ?>
                        <input type="hidden" name="id" value="<?= $escape($editId) ?>">
                        <input type="hidden" name="revision" value="<?= $escape($editRevision) ?>">
                    <?php endif ?>
                    <label for="projectName">Project name</label>
                    <input id="projectName" name="name" maxlength="80" required value="<?= $escape($projectName) ?>" placeholder="Client website">
                    <label for="workspaceFolder">Folder path</label>
                    <div class="workspacePickerRow">
                        <input id="workspaceFolder" name="folder" maxlength="2048" spellcheck="false" required aria-describedby="projectFolderHelp"
                            placeholder="sites/example" value="<?= $escape($projectFolder) ?>">
                        <button type="button" data-browse-folders aria-expanded="false" aria-controls="workspaceFolderBrowser"><?= titlebarIcon('folder-tree') ?>Browse folders</button>
                    </div>
                    <small id="projectFolderHelp">Relative to <code><?= $escape($projectBoundary) ?></code><br>
                        <?= $editing ? 'Save open files before changing the project folder.' : 'Choose an existing folder. Your files stay in place.' ?></small>
                    <?php folderBrowser('Approval folder', switchImmediately: false); ?>
                    <fieldset class="projectModes">
                        <legend>Project mode</legend>
                        <?php
                        $descriptions = [
                            'local'=>'Save changes directly to the folder.',
                            'live'=>'Review edits and uploads before publishing.',
                            'readonly'=>'Browse files without making changes.',
                        ];
                        foreach (\FileMagician\Core\Configuration\Projects::modeLabels() as $value => $label): ?>
                            <label>
                                <input type="radio" name="mode" value="<?= $escape($value) ?>" <?= $projectMode === $value ? 'checked' : '' ?> required>
                                <span><?= $escape($label) ?></span>
                                <small><?= $descriptions[$value] ?></small>
                            </label>
                        <?php endforeach ?>
                    </fieldset>
                    <small>Published PHP runs with your hosting permissions.</small>
                    <div class="toolbar">
                        <button type="submit" class="primary" name="action" value="<?= $editing ? 'update' : 'add' ?>">
                            <?= titlebarIcon($editing ? 'check' : 'plus') ?><?= $editing ? 'Save changes' : 'Add project' ?>
                        </button>
                        <a href="<?= $escape($projectsUrl) ?>">Cancel</a>
                    </div>
                </form>
            </div>
        <?php endif ?>
    </main>
    </div>
    <?php
    renderStatusBar(count($projects) === 1 ? '1 project' : count($projects) . ' projects', $page);
    settingsDrawer();
    renderToast();
    ?>
    <script type="module" src="<?= $escape(assetUrl('assets/js/system.js')) ?>"></script>
</body>
</html>
