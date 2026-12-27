<?php
declare(strict_types=1);

/** Canvas zoom controls for the image editor status bar. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderImageZoom(): void
{
    ?>
<div class="zoomControls footerCenterControls" id="zoomControls" role="group" aria-label="Canvas zoom">
    <button type="button" class="status-control" id="zoomOut" title="Zoom out" aria-label="Zoom out">−</button>
    <button type="button" class="status-control" id="zoomFit" title="Fit image">Fit</button>
    <output id="zoomLevel" aria-live="polite">100%</output>
    <button type="button" class="status-control" id="zoomIn" title="Zoom in" aria-label="Zoom in">+</button>
</div>
    <?php
}
