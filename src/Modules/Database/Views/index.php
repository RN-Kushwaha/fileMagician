<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead('Database · fileMagician', csrfToken(), sidebar: true); ?>
</head>
<body class="systemPage" data-page="database" data-database-readonly="<?= \FileMagician\Core\Configuration\Projects::mode() === 'readonly' ? '1' : '0' ?>"
    data-route-config="<?= h(json_encode(routeConfig(), JSON_THROW_ON_ERROR), ENT_QUOTES) ?>"
    data-route-base="<?= h(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>"
    data-shortcut-scope="<?= h(browserShortcutScope()) ?>" data-login-url="<?= h(authUrl()) ?>">
<?php
renderPagebar($page, $pageTitle, $refreshUrl);
require __DIR__ . '/workspace.php';
renderStatusBar($statusLabel, $page);
settingsDrawer();
renderToast();
?>
<script type="module" src="<?= h(assetUrl('assets/js/system.js')) ?>"></script>
</body>
</html>
