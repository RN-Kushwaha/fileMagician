<?php
declare(strict_types=1);

/** Render the common document metadata and assets before any page-specific scripts. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderPageHead(string $title, ?string $csrf = null, bool $touchIcon = true, bool $sidebar = false, ?string $preload = null): void
{
    ?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($csrf !== null): ?>
        <meta name="csrf-token" content="<?= h($csrf) ?>">
    <?php endif ?>
    <title><?= h($title) ?></title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= h(assetUrl('favicon-32x32.png')) ?>">
    <?php if ($touchIcon): ?>
        <link rel="apple-touch-icon" sizes="180x180" href="<?= h(assetUrl('apple-touch-icon.png')) ?>">
    <?php endif ?>
    <link rel="stylesheet" href="<?= h(assetUrl('assets/css/style.css')) ?>">
    <?php if ($preload): ?>
        <link rel="modulepreload" href="<?= h($preload) ?>">
    <?php endif ?>
    <?php if ($sidebar): ?>
        <script src="<?= h(assetUrl('assets/js/sidebar-width.js')) ?>"></script>
    <?php endif;
}
