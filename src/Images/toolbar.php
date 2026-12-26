<?php
declare(strict_types=1);

/** Image-specific actions for the common titlebar. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderImageToolbar(): void
{
    ?>
<div class="studioActions toolbarControls" role="group" aria-label="Image editor actions">
    <div class="studioModes toolbarControls" role="group" aria-label="Canvas tools">
        <button id="selectTool" type="button" class="iconButton active" aria-pressed="true" disabled>Select</button>
        <button id="crop" type="button" class="iconButton" aria-pressed="false" aria-controls="cropSettings" disabled>Crop</button>
        <button id="draw" type="button" class="iconButton" aria-pressed="false" aria-controls="brushPresets brushSettings" disabled>Draw</button>
    </div>
    <span id="editStatus" role="status"></span>
    <button id="newCanvas" type="button" aria-label="New canvas" title="New canvas"><i data-lucide="image-plus" aria-hidden="true"></i><span>New canvas</span></button>
    <button id="undo" disabled>Undo</button><button id="redo" disabled>Redo</button>
    <button id="download" disabled>PNG</button>
    <button id="saveImage" class="primary" disabled>Save</button>
    <button id="toggleInspector" type="button" aria-label="Toggle image inspector" aria-controls="inspector" aria-expanded="true">Inspector</button>
</div>
    <?php
}
