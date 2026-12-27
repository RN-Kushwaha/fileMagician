<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

/** Render a toolbar action. Attribute names are fixed by the calling template. */
function button(string $id, string $label, string $icon, string $class, array $attributes = []): void
{
    ?>
<button id="<?= h($id) ?>" type="button"<?= $class === '' ? '' : ' class="' . h($class) . '"' ?> aria-label="<?= h($label) ?>" title="<?= h($label) ?>"<?php
    foreach ($attributes as $name => $value) {
        echo ' ', $name, $value === true ? '' : '="' . h($value) . '"';
    }
    ?>><i data-lucide="<?= h($icon) ?>" aria-hidden="true"></i></button>
    <?php
}
