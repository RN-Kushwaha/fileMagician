<?php
declare(strict_types=1);

/** Render a single authenticated settings category at a shareable URL. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$sections = settingsSections();
$section = $_GET['section'] ?? 'editor';
if (!is_string($section) || !isset($sections[$section])) $section = 'editor';
$page = 'settings';
$pageTitle = $sections[$section];
$refreshUrl = routeUrl($page, $section === 'editor' ? [] : ['section'=>$section]);
$database = $section === 'editor' ? FileMagician\Storage\Database::open() : null;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= $_SESSION['csrf'] ?>">
    <title><?= htmlspecialchars($sections[$section]) ?> · Settings · fileMagician</title>
    <link rel="icon" href="<?= htmlspecialchars(appBase()) ?>favicon.ico">
    <link rel="stylesheet" href="<?= htmlspecialchars(appBase()) ?>assets/css/style.css">
    <script src="<?= htmlspecialchars(appBase()) ?>assets/js/sidebar-width.js"></script>
</head>
<body class="systemPage settingsPage" data-page="settings"
    data-route-config="<?= htmlspecialchars(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= htmlspecialchars(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>">
<?php require __DIR__ . '/../Shared/pagebar.php'; ?>
<div class="systemLayout">
    <aside class="workspaceSidebar systemNav" id="systemSidebar" aria-label="Settings categories">
        <h2>Settings</h2>
        <nav>
            <?php foreach ($sections as $key => $label): ?>
                <a data-settings="<?= $key ?>" href="<?= htmlspecialchars(routeUrl('settings', $key === 'editor' ? [] : ['section'=>$key])) ?>"
                   <?= $key === $section ? 'aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?></a>
            <?php endforeach ?>
        </nav>
    </aside>
    <?php require __DIR__ . '/../Shared/sidebarGrip.php'; ?>
    <main id="settings" data-editor-preferences="<?= htmlspecialchars(json_encode($database?->preferences())) ?>">
        <section class="settingsContent" data-settings-panel="<?= $section ?>">
            <?php require __DIR__ . '/controls.php'; ?>
            <p class="settingsNote"><?= $section === 'editor' && $database ? 'Code editor settings sync through SQLite.' : 'These settings are saved in this browser.' ?></p>
        </section>
    </main>
</div>
<?php $statusLabel = $sections[$section]; require __DIR__ . '/../Shared/statusBar.php'; ?>
<?php require __DIR__ . '/../Terminal/hosting.php'; ?>
<?php require __DIR__ . '/../Shared/toast.php'; ?>
<script type="module" src="<?= htmlspecialchars(appBase()) ?>assets/js/system.js"></script>
</body>
</html>
