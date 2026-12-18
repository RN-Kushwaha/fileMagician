<?php
declare(strict_types=1);

/** Shared navigation for the standalone Settings and Server pages. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<header class="topbar pagebar">
    <button type="button" id="toggleExplorer" aria-label="Toggle sidebar" title="Toggle sidebar" aria-controls="systemSidebar" aria-expanded="true">
        <i data-lucide="panel-left"></i>
    </button>
    <?php require __DIR__ . '/workspaceTabs.php'; ?>
    <h1 class="pageHeading" id="pageHeading"><?= htmlspecialchars($pageTitle) ?></h1>
    <a id="refreshHandler" href="<?= htmlspecialchars($refreshUrl) ?>" title="Refresh page" aria-label="Refresh page"><i data-lucide="refresh-cw"></i></a>
    <?php require __DIR__ . '/../Auth/profile.php'; ?>
</header>
