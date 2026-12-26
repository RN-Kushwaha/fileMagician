<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

use FileMagician\Storage\Projects;
use FileMagician\Storage\State;

$fromProject = $_GET['from'] ?? null;
$projectPageParams = Projects::validReference($fromProject) ? ['from'=>$fromProject] : [];
$projectsUrl = routeUrl('projects', $projectPageParams);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['browseWorkspace'])) {
    respond(static fn() => State::projectFolders($_POST['workspaceFolder'] ?? ''));
}

$projectError = '';
$projectName = '';
$projectFolder = '';
$projectMode = Projects::effectiveMode([]);
$editId = $_GET['edit'] ?? null;
$editRevision = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $editId = $action === 'update' ? ($_POST['id'] ?? null) : null;
    $editRevision = is_string($_POST['revision'] ?? null) ? substr($_POST['revision'], 0, 64) : '';
    try {
        match ($action) {
            'remove' => Projects::remove($_POST['id'] ?? null),
            'add' => Projects::add($_POST['name'] ?? null, $_POST['folder'] ?? null, $_POST['mode'] ?? null),
            'update' => Projects::update($editId, $_POST['name'] ?? null, $_POST['folder'] ?? null, $editRevision, $_POST['mode'] ?? null),
            default => throw new RuntimeException('Choose a project action.', 400),
        };
        header('Location: ' . $projectsUrl, true, 303);
        exit;
    } catch (RuntimeException $error) {
        if (!in_array($error->getCode(), [400, 403, 404, 409, 503], true)) throw $error;
        httpResCode($error->getCode());
        $projectError = $error->getMessage();
        $projectName = is_string($_POST['name'] ?? null) ? substr($_POST['name'], 0, 80) : '';
        $projectFolder = is_string($_POST['folder'] ?? null) ? substr($_POST['folder'], 0, 2048) : '';
        if (is_string($_POST['mode'] ?? null)) $projectMode = $_POST['mode'];
    }
}
try {
    $projects = Projects::all();
    $projectBoundary = Projects::managed() ? null : State::projectBoundary();
} catch (RuntimeException $error) {
    httpResCode(503);
    $projectError = 'The approved project configuration is unavailable.';
    $projects = [];
    $projectBoundary = null;
}
$editingId = Projects::findId($editId, $projects);
$editing = $projectBoundary !== null && $editingId !== null;
if ($editing && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $project = $projects[$editingId];
    $projectName = $project['name'];
    $projectMode = Projects::effectiveMode($project);
    $root = $project['root'];
    $prefix = $projectBoundary . '/';
    $projectFolder = $root === $projectBoundary ? '.' : (str_starts_with($root, $prefix) ? substr($root, strlen($prefix)) : '');
    $editRevision = Projects::revision($project);
} elseif ($editId !== null && !$editing && $projectError === '') {
    httpResCode($projectBoundary === null ? 403 : 404);
    $projectError = $projectBoundary === null ? 'Approved projects are managed by the server configuration.' : 'Project not found.';
}
$escape = static fn(string $value): string => h($value, ENT_QUOTES | ENT_SUBSTITUTE);
$returnId = Projects::findId($fromProject, $projects);
$projectReturnParams = $returnId !== null ? ['project'=>$projects[$returnId]['slug']] : [];
$hasDefaultWorkspace = !Projects::managed();
$canOpenWorkspace = $projectReturnParams || $hasDefaultWorkspace;
$page = 'projects';
$pageTitle = 'Projects';
$refreshUrl = routeUrl('projects', ($editing ? ['edit'=>$editId] : []) + $projectPageParams);
fileMagicianPolicy(httpsMedia:true);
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
                                        <a href="<?= $escape(routeUrl('database', ['project'=>$project['slug']])) ?>" target="_blank" rel="noopener"
                                            aria-label="<?= $escape('Open database for ' . $project['name']) ?>" title="Opens in a new tab">Database</a>
                                    </div>
                                </div>
                                <div class="projectRowActions">
                                    <small class="projectMode" data-mode="<?= $escape(Projects::effectiveMode($project)) ?>"><?= $escape(Projects::modeLabels()[Projects::effectiveMode($project)]) ?></small>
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
                <?php if (Projects::managed() && $projectError === ''): ?><p class="projectsNote">Projects are managed by the server configuration.</p><?php endif ?>
            </section>
            <?php if ($projectBoundary !== null): ?>
                <?php $rootLabel = 'Approval folder'; $switchImmediately = false; ?>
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
                            <?php foreach (Projects::modeLabels() as $value => $label): ?>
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
    <?php renderStatusBar(count($projects) === 1 ? '1 project' : count($projects) . ' projects', $page); ?>
    <?php settingsDrawer(); ?>
    <?php renderToast(); ?>
    <script type="module" src="<?= $escape(assetUrl('assets/js/system.js')) ?>"></script>
</body>
</html>
