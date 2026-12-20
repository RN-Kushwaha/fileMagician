<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$page = 'database';
$pageTitle = $statusLabel = 'Database';
$refreshUrl = routeUrl($page);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrfToken()) ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Database · fileMagician</title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars(publicAssetUrl('favicon-32x32.png')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= htmlspecialchars(publicAssetUrl('apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(publicAssetUrl('assets/css/style.css')) ?>">
    <script src="<?= htmlspecialchars(publicAssetUrl('assets/js/sidebar-width.js')) ?>"></script>
</head>
<body class="systemPage" data-page="database"
    data-route-config="<?= htmlspecialchars(json_encode(routeConfig(), JSON_THROW_ON_ERROR), ENT_QUOTES) ?>"
    data-route-base="<?= htmlspecialchars(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>"
    data-shortcut-scope="<?= htmlspecialchars(browserShortcutScope()) ?>" data-login-url="<?= htmlspecialchars(authUrl()) ?>">
<?php require __DIR__ . '/../Shared/php/pagebar.php'; ?>
<?php require __DIR__ . '/workspace.php'; ?>
<?php require __DIR__ . '/../Shared/php/statusBar.php'; ?>
<?php require __DIR__ . '/../Settings/drawer.php'; ?>
<?php require __DIR__ . '/../Terminal/hosting.php'; ?>
<?php require __DIR__ . '/../Shared/php/toast.php'; ?>
<script type="module" src="<?= htmlspecialchars(publicAssetUrl('assets/js/system.js')) ?>"></script>
</body>
</html>
