<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function builderToolbar(?string $builderProject, string $builderScope): void
{
    ?>
<div class="builderPageBar toolbarControls">
    <div id="builderPages" role="tablist" aria-label="Site pages"></div>
    <button id="builderNewPage" class="iconButton" type="button" title="Add page" aria-label="Add page" aria-haspopup="dialog"><i data-lucide="plus" aria-hidden="true"></i></button>
</div>
<div class="builderBarActions studioActions toolbarControls" role="group" aria-label="Page builder actions">
    <?php if ($builderProject !== null): ?>
        <nav class="builderScopes studioModes toolbarControls" aria-label="Draft workspace">
            <?php foreach (['account'=>['Account sandbox', 'user-round'], 'project'=>['Project draft', 'folders']] as $scope=>[$label, $icon]): ?>
                <a class="iconButton" href="<?= h(routeUrl('builder', $scope === 'account' ? ['scope'=>'account'] : [])) ?>"
                    aria-label="<?= $label ?>" title="<?= $label ?>" <?= $builderScope === $scope ? 'aria-current="page"' : '' ?>><?= titlebarIcon($icon) ?></a>
            <?php endforeach ?>
        </nav>
    <?php endif ?>
    <?php foreach ([
        ['builderUndo', 'Undo', 'undo-2'], ['builderRedo', 'Redo', 'redo-2'],
        ['builderSource', 'Edit HTML', 'code-xml'], ['builderPresent', 'Preview page in new tab', 'play'], ['builderImport', 'Import JSON', 'upload'], ['builderJson', 'Download JSON', 'file-json'],
        ['builderInbox', 'Form inbox', 'inbox'], ['builderHtml', 'Export site ZIP', 'file-archive'], ['builderSave', 'Save draft', 'save'],
    ] as [$id, $label, $icon]): ?>
        <?php
        $attributes = $id === 'builderSource' ? ['aria-controls'=>'builderSourcePanel', 'aria-expanded'=>'false'] : [];
        button($id, $label, $icon, $id === 'builderSave' ? 'iconButton primary' : 'iconButton', $attributes + ['disabled'=>true]);
        ?>
    <?php endforeach ?>
    <button id="toggleInspector" type="button" class="iconButton" aria-label="Toggle inspector" title="Toggle inspector"
        aria-controls="inspector" aria-expanded="true"><i data-lucide="panel-right" aria-hidden="true"></i></button>
    <input id="builderFile" type="file" accept=".json,application/json" hidden>
</div>
    <?php
}
