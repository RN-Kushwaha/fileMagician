<?php
declare(strict_types=1);

/** Image-specific actions for the common titlebar. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<div class="studioActions" role="group" aria-label="Image editor actions">
    <span id="editStatus" role="status"></span>
    <button id="undo" disabled>Undo</button><button id="redo" disabled>Redo</button>
    <button id="download" disabled>PNG</button>
    <button id="saveImage" class="primary" disabled>Save</button>
    <button id="toggleInspector" type="button" aria-label="Toggle image inspector" aria-controls="inspector" aria-expanded="true">Inspector</button>
</div>
