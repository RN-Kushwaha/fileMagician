<?php
declare(strict_types=1);

/** Load view functions once for the request and for the single-file release. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

require __DIR__ . '/pageHead.php';
require __DIR__ . '/inspectorFields.php';
require __DIR__ . '/iconButton.php';
require __DIR__ . '/pagebar.php';
require __DIR__ . '/workspaceTabs.php';
require __DIR__ . '/statusBar.php';
require __DIR__ . '/appearance.php';
require __DIR__ . '/toast.php';
require __DIR__ . '/sidebarGrip.php';
require __DIR__ . '/../../Storage/notesDrawer.php';
require __DIR__ . '/../../Files/toolbar.php';
require __DIR__ . '/../../Pages/toolbar.php';
require __DIR__ . '/../../Auth/profile.php';
require __DIR__ . '/../../Auth/backupCodeControls.php';
require __DIR__ . '/../../Images/toolbar.php';
require __DIR__ . '/../../Database/views.php';
require __DIR__ . '/../../Pages/previewControls.php';
require __DIR__ . '/../../Images/zoom.php';
require __DIR__ . '/../../Settings/drawer.php';
require __DIR__ . '/../../Settings/workspaceFields.php';
require __DIR__ . '/../../Settings/folderBrowser.php';
require __DIR__ . '/../../Images/backgroundFields.php';
require __DIR__ . '/../../Auth/footer.php';
