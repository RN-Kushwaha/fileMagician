<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderPreviewControls(): void
{
    ?>
<div class="footerCenterControls" role="group" aria-label="Page controls">
    <?php
    button('builderClearPage', 'Clear page components', 'trash-2', 'status-control', ['disabled'=>true]);
    button('builderDesktop', 'Desktop preview', 'monitor', 'status-control', ['aria-pressed'=>'true']);
    button('builderMobile', 'Mobile preview', 'smartphone', 'status-control', ['aria-pressed'=>'false']);
    ?>
</div>
    <?php
}
