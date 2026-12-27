<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function backgroundFields(): void
{
    ?>
<fieldset class="canvasBackgroundOptions">
    <legend>Background</legend>
    <?php foreach (['transparent'=>'Transparent', 'white'=>'White', 'dark'=>'Dark'] as $value => $label): ?>
        <label>
            <input class="visuallyHidden" name="background" type="radio" value="<?= $value ?>" <?= $value === 'transparent' ? 'checked' : '' ?>>
            <span><i data-background-swatch="<?= $value ?>" aria-hidden="true"></i><?= $label ?></span>
        </label>
    <?php endforeach ?>
    <input type="radio" name="background" value="custom" hidden>
    <label class="canvasCustomBackground"><input name="color" type="color" value="#e2e8f0"><span>Custom</span></label>
</fieldset>
    <?php
}
