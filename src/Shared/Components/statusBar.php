<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderStatusBar(string $statusLabel = '', string $page = '', bool $statusShowZoom = false): void
{
    $buildInfo = FileMagician\Modules\Server\Services\BuildInfo::current();
    ?>
<footer id="metadata" aria-label="Workspace status">
    <div class="footerStatus">
        <span id="details" title="<?= h($statusLabel) ?>"><?= h($statusLabel) ?></span>
        <?php if ($page === 'builder'): ?>
            <output id="builderStatus" role="status">Loading draft…</output>
        <?php endif ?>
        <span id="line"></span>
    </div>
    <?php if ($statusShowZoom): ?>
        <?php renderImageZoom(); ?>
    <?php elseif ($page === 'builder'): ?>
        <?php renderPreviewControls(); ?>
    <?php endif ?>
    <div class="footerEnd">
        <nav class="footerLinks" aria-label="About fileMagician">
            <?php if ($buildInfo['releaseUrl'] !== null): ?>
                <a class="appVersion" data-build-kind="tag" href="<?= h($buildInfo['releaseUrl']) ?>" target="_blank" rel="noopener noreferrer" title="<?= h($buildInfo['hint']) ?>" aria-label="<?= h($buildInfo['label']) ?> release on GitHub"><?= h($buildInfo['label']) ?></a>
            <?php else: ?>
                <span class="appVersion" data-build-kind="<?= h($buildInfo['kind']) ?>" title="<?= h($buildInfo['hint']) ?>" aria-label="<?= h($buildInfo['hint']) ?>"><?= h($buildInfo['label']) ?></span>
            <?php endif ?>
            <a href="https://www.buymeacoffee.com/RNkushwaha" target="_blank" rel="noopener noreferrer" title="Support fileMagician">Buy me a coffee</a>
        </nav>
        <div class="footerBrand"><span title="Copyright">©</span><a href="https://github.com/RN-Kushwaha/fileMagician" target="_blank" rel="noopener noreferrer" aria-label="fileMagician repository" title="Open the fileMagician repository"><img src="<?= h(assetUrl('images/logo.png')) ?>" width="1024" height="280" alt=""></a></div>
    </div>
</footer>
    <?php
}
