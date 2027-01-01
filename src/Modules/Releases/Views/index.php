<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en">
<head><?php renderPageHead('Staging & releases · ' . $project, csrfToken(), sidebar: true); ?></head>
<body class="systemPage" data-page="projects" data-route-config="<?= h(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= h(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" data-login-url="<?= h(authUrl()) ?>">
    <?php renderPagebar('projects', 'Staging & releases · ' . $project, routeUrl('releases'), projectsUrl: routeUrl('projects', $projectPageParams),
        pageActions: static function () { ?>
            <button type="button" id="planStage" title="New workspace" aria-label="New workspace"><?= titlebarIcon('plus') ?></button>
        <?php }); ?>
    <div class="systemLayout">
    <?php renderProjectSidebar('releases', $projectPageParams, $canEdit); ?>
    <main class="projectsMain">
        <div class="releaseShell">
            <div class="releaseLive"><?= titlebarIcon('folders') ?><strong>Live folder</strong> <code id="liveFolder"></code></div>
            <p id="releaseStatus" role="status"></p>
            <section id="recoveryNotice" hidden></section>
            <section id="stagePlan" hidden>
                <h2>Review the starting snapshot</h2>
                <p id="planSummary"></p>
                <dl id="planPaths"></dl>
                <details><summary>Excluded files and folders</summary>
                    <p>Hidden paths, recognized configuration, credentials, dependencies, archives, caches, uploads, storage and database files stay out of releases.</p>
                    <div id="planSkips"></div>
                </details>
                <p>Copying files cannot isolate databases, mail, payments, scheduled jobs or external services. Configure test credentials and persistent paths separately before running staging code.</p>
                <form id="createStage" method="post">
                    <label>Workspace name <input name="name" required maxlength="80" placeholder="Homepage refresh"></label>
                    <button class="primary">Create copy</button>
                    <button id="cancelStage" type="button">Cancel</button>
                </form>
            </section>
            <div id="stageStart" class="releaseLive" hidden>
                <?= titlebarIcon('git-branch') ?>
                <div>
                    <h2>Create a staging workspace</h2>
                    <p>Edit a copy of the live files, review the differences, then publish.</p>
                </div>
                <button class="primary" type="button" id="startStage"><?= titlebarIcon('plus') ?>New workspace</button>
            </div>
            <section id="stageWorkspace" aria-label="Selected staging workspace"></section>
            <div>
                <h2>Release history</h2>
                <div id="releaseList"></div>
                <p id="releaseRetention"></p>
            </div>
        </div>
    </main>
    </div>
    <?php renderStatusBar($project, 'projects'); settingsDrawer(); renderToast(); ?>
    <script type="module" src="<?= h(assetUrl('assets/js/releases.js')) ?>"></script>
</body>
</html>
