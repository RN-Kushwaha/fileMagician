<?php
declare(strict_types=1);

/** Render the server report or one activity section without loading a workspace. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
require __DIR__ . '/../../Storage/views.php';
$view = $_SERVER['REQUEST_METHOD'] === 'POST' ? 'server' : ($_GET['view'] ?? 'server');
if (!is_string($view) || !isset($views[$view])) $view = 'server';
$query = $_GET['q'] ?? '';
if (!is_string($query) || strlen($query) > 200) {
    httpResCode(400);
    exit('Invalid search.');
}
$escape = static fn($value) => h((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$page = 'server';
$pageTitle = $views[$view] ?? 'Server information';
$refreshUrl = routeUrl($page, $view === 'server' ? ($query === '' ? [] : ['q'=>$query]) : ['view'=>$view]);
if ($view === 'server') {
    require __DIR__ . '/../../Server/reportData.php';
}
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead($pageTitle . ' · fileMagician', csrfToken(), sidebar: true); ?>
</head>
<body class="serverInfo systemPage" data-page="server" data-system-view="<?= $escape($view) ?>"
    data-route-config="<?= $escape(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= $escape(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>"
    data-shortcut-scope="<?= $escape(browserShortcutScope()) ?>" data-login-url="<?= $escape(authUrl()) ?>">
<?php renderPagebar($page, $pageTitle, $refreshUrl); ?>
<div class="systemLayout">
    <aside class="workspaceSidebar systemNav" id="systemSidebar" aria-label="Server sections">
        <h2>Server</h2>
        <nav>
            <a href="<?= $escape(routeUrl('server')) ?>" data-system-view="server" <?= $view === 'server' ? 'aria-current="page"' : '' ?>>Server information</a>
            <span>Activity &amp; history</span>
            <?php foreach ($views as $key => $label): ?>
                <a href="<?= $escape(routeUrl('server', ['view'=>$key])) ?>" data-system-view="<?= $escape($key) ?>"
                   <?= $view === $key ? 'aria-current="page"' : '' ?>><?= $escape($label) ?></a>
            <?php endforeach ?>
        </nav>
    </aside>
    <?php renderSidebarGrip(); ?>
    <main>
        <?php if ($view === 'server'): ?>
            <?php require __DIR__ . '/../../Server/report.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/../../Storage/panel.php'; ?>
        <?php endif ?>
    </main>
</div>
<?php renderStatusBar($views[$view] ?? 'Server information', $page); ?>
<?php settingsDrawer(); ?>
<?php renderToast(); ?>
<script type="module" src="<?= h(assetUrl('assets/js/system.js')) ?>"></script>
</body>
</html>
