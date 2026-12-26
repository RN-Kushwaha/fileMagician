<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function numberField(string $id, string $label, int $min, int $max, ?string $placeholder = null, ?int $step = null): void
{
    ?>
<label class="inspectorField"><span><?= h($label) ?></span><input id="<?= h($id) ?>" type="number" min="<?= $min ?>" max="<?= $max ?>"<?= $placeholder === null ? '' : ' placeholder="' . h($placeholder) . '"' ?><?= $step === null ? '' : ' step="' . $step . '"' ?>></label>
    <?php
}

function renderField(string $name, string $label, ?string $placeholder = null, ?int $maxLength = null, bool $required = false, ?int $value = null, ?int $min = null, ?int $max = null): void
{
    echo '<label class="compactField"><span>', h($label), '</span><input name="', h($name), '"';
    if ($min !== null && $max !== null) echo ' type="number" min="', $min, '" max="', $max, '"';
    if ($value !== null) echo ' value="', $value, '"';
    if ($placeholder !== null) echo ' placeholder="', h($placeholder), '"';
    if ($maxLength !== null) echo ' maxlength="', $maxLength, '"';
    if ($required) echo ' required';
    echo '></label>';
}
