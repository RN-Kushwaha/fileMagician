<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderSidebarGrip(): void
{
    ?>
<div id="sidebarResize" class="resizeGrip sidebarGrip" role="separator" tabindex="0" aria-label="Resize sidebar" aria-orientation="vertical" aria-valuemin="180" aria-valuemax="800"></div>
    <?php
}
