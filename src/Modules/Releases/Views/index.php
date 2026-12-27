<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en">
<head><?php renderPageHead('Staging & releases · ' . $project, csrfToken()); ?></head>
<body class="releasePage systemPage" data-page="releases" data-route-config="<?= h(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= h(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" data-login-url="<?= h(authUrl()) ?>">
    <?php renderPagebar('releases', 'Staging & releases', routeUrl('releases')); ?>
    <main>
        <div class="releaseShell">
            <div class="releaseHeading">
                <div><a href="<?= h(routeUrl('manager')) ?>">← <?= h($project) ?></a>
                    <h1>Staging &amp; releases</h1></div>
                <button type="button" class="primary" id="planStage">Create staging workspace</button>
            </div>
            <div class="releaseLive"><strong>Live folder</strong> <code id="liveFolder"></code></div>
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
            <div class="releaseGrid">
                <aside><h2>Workspaces</h2><nav id="stageList" aria-label="Staging workspaces"></nav></aside>
                <section id="stageWorkspace" aria-label="Selected staging workspace"></section>
            </div>
            <section>
                <h2>Release history</h2>
                <p id="releaseRetention"></p>
                <div id="releaseList"></div>
            </section>
        </div>
    </main>
    <?php renderStatusBar($project, 'releases'); settingsDrawer(); renderToast(); ?>
    <script type="module" src="<?= h(assetUrl('assets/js/releases.js')) ?>"></script>
</body>
</html>
