<?php
declare(strict_types=1);

/** Render the server report or one activity section without loading a workspace. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
require __DIR__ . '/../../Storage/views.php';
$view = $_SERVER['REQUEST_METHOD'] === 'POST' ? 'server' : ($_GET['view'] ?? 'server');
if (!is_string($view) || !isset($views[$view])) $view = 'server';
$query = $_GET['q'] ?? '';
if (!is_string($query) || strlen($query) > 200) {
    http_response_code(400);
    exit('Invalid search.');
}
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$page = 'server';
$pageTitle = $views[$view] ?? 'Server information';
$refreshUrl = routeUrl($page, $view === 'server' ? ($query === '' ? [] : ['q'=>$query]) : ['view'=>$view]);
if ($view === 'server') {
    ob_start();
    require __DIR__ . '/../../Server/report.php';
    $report = ob_get_clean();
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="<?= $escape(csrfToken()) ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($views[$view] ?? 'Server information') ?> · fileMagician</title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars(publicAssetUrl('favicon-32x32.png')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= htmlspecialchars(publicAssetUrl('apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(publicAssetUrl('assets/css/style.css')) ?>">
    <script src="<?= htmlspecialchars(publicAssetUrl('assets/js/sidebar-width.js')) ?>"></script>
</head>
<body class="serverInfo systemPage" data-page="server" data-system-view="<?= $escape($view) ?>"
    data-route-config="<?= $escape(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= $escape(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>"
    data-shortcut-scope="<?= $escape(browserShortcutScope()) ?>" data-login-url="<?= $escape(authUrl()) ?>">
<?php require __DIR__ . '/pagebar.php'; ?>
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
    <?php require __DIR__ . '/sidebarGrip.php'; ?>
    <main>
        <?php if ($view === 'server'): ?>
            <?= $report ?>
        <?php else: ?>
            <?php require __DIR__ . '/../../Storage/panel.php'; ?>
        <?php endif ?>
    </main>
</div>
<?php $statusLabel = $views[$view] ?? 'Server information'; require __DIR__ . '/statusBar.php'; ?>
<?php require __DIR__ . '/../../Settings/drawer.php'; ?>
<?php require __DIR__ . '/../../Terminal/hosting.php'; ?>
<?php require __DIR__ . '/toast.php'; ?>
<script type="module" src="<?= htmlspecialchars(publicAssetUrl('assets/js/system.js')) ?>"></script>
</body>
</html>
