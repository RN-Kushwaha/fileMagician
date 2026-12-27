<?php
declare(strict_types=1);

/** Display preferences shared by sign-in, the workspace and the image studio. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderAppearance(bool $inlineAppearance = false): void
{
    ?>
<?php if ($inlineAppearance): ?>
    <button type="button" id="modeSwitch" title="Switch theme" aria-label="Switch theme"></button>
    <div class="profileSkins">
        <span id="profileSkinLabel">Accent color</span>
        <div id="swatches" role="group" aria-labelledby="profileSkinLabel"></div>
    </div>
<?php else: ?>
<div class="appearance toolbarControls">
    <button type="button" id="modeSwitch" title="Switch theme" aria-label="Switch theme"></button>
    <button type="button" id="skinSwitch" title="Accent color" aria-label="Accent color" popovertarget="skinMenu"></button>
    <div id="skinMenu" class="menu" popover>
        <strong>Accent color</strong>
        <div id="swatches" role="group" aria-label="Accent color"></div>
    </div>
</div>
<?php endif ?>
<script type="module" src="<?= h(assetUrl('assets/js/appearance.js')) ?>"></script>
    <?php
}
