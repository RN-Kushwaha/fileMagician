<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en" data-sidebar-width-key="fileMagician.builderSidebarWidth">
<head>
    <?php
    $entryUrl = assetUrl('assets/js/page-builder.js');
    renderPageHead('Page builder · ' . $builderContext, csrfToken(), sidebar: true, preload: $entryUrl);
    ?>
</head>
<body class="studio builderPage" data-page="builder"
    data-media-library="<?= $escape(json_encode(\FileMagician\Modules\MediaLibrary\Services\MediaLibrary::catalog(), JSON_THROW_ON_ERROR)) ?>" data-route-config="<?= $escape(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= $escape(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" data-builder-scope="<?= $builderScope ?>" data-builder-site="<?= $builderSite ?>" data-builder-draft-key="<?= $builderDraftKey ?>">
    <?php renderPagebar('builder', builderProject: $builderProject, builderScope: $builderScope); ?>
    <div id="builder" class="studioBody" aria-busy="true">
        <?php
        require __DIR__ . '/library.php';
        renderSidebarGrip();
        require __DIR__ . '/workspace.php';
        require __DIR__ . '/inspector.php';
        ?>
    </div>
    <?php
    require __DIR__ . '/inbox.php';
    require __DIR__ . '/projects.php';
    require __DIR__ . '/components.php';
    require __DIR__ . '/pagePicker.php';
    renderStatusBar($builderContext, 'builder');
    settingsDrawer();
    renderToast();
    ?>
    <script type="module" src="<?= $escape($entryUrl) ?>"></script>
</body>
</html>
