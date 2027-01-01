<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderStatusBar(string $statusLabel = '', string $page = '', bool $statusShowZoom = false): void
{
    $buildInfo = FileMagician\Modules\Server\Services\BuildInfo::current();
    $updates = FileMagician\Modules\Server\Services\UpdateCheck::cached();
    ?>
<footer id="metadata" aria-label="Workspace status">
    <div class="footerStatus">
        <span id="details" title="<?= h($statusLabel) ?>"><?= h($statusLabel) ?></span>
        <?php if ($page === 'builder'): ?>
            <output id="builderStatus" role="status">Loading draft…</output>
        <?php endif ?>
        <?php if ($page === 'mail'): ?><span id="mailMode"></span><?php endif ?>
        <span id="line"></span>
    </div>
    <?php
    if ($statusShowZoom) {
        renderImageZoom();
    } elseif ($page === 'builder') {
        renderPreviewControls();
    }
    ?>
    <div class="footerEnd">
        <nav class="footerLinks" aria-label="About fileMagician">
            <?php if ($buildInfo['releaseUrl'] !== null): ?>
                <a class="appVersion" data-build-kind="tag" href="<?= h($buildInfo['releaseUrl']) ?>" target="_blank" rel="noopener noreferrer" title="<?= h($buildInfo['hint']) ?>" aria-label="<?= h($buildInfo['label']) ?> release on GitHub"><?= h($buildInfo['label']) ?></a>
            <?php else: ?>
                <span class="appVersion" data-build-kind="<?= h($buildInfo['kind']) ?>" title="<?= h($buildInfo['hint']) ?>" aria-label="<?= h($buildInfo['hint']) ?>"><?= h($buildInfo['label']) ?></span>
            <?php endif ?>
            <button type="button" class="status-control" id="updateButton" popovertarget="updatePanel"
                title="Check for updates" aria-label="Check for updates">
                <svg viewBox="-4 -4 32 32" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 17V7m-5 5 5-5 5 5"/>
                    <circle id="updateDot" hidden cx="21" cy="3" r="7" fill="#ffd57a" stroke="#242b40"/>
                </svg>
            </button>
            <a href="https://www.buymeacoffee.com/RNkushwaha" target="_blank" rel="noopener noreferrer" title="Support fileMagician">Buy me a coffee</a>
        </nav>
        <div class="footerBrand"><span title="Copyright">©</span><a href="https://github.com/RN-Kushwaha/fileMagician" target="_blank" rel="noopener noreferrer" aria-label="fileMagician repository" title="Open the fileMagician repository"><img src="<?= h(assetUrl('images/logo.png')) ?>" width="1024" height="280" alt=""></a></div>
    </div>
</footer>
<section popover id="updatePanel" class="inlinePanel compactFormPanel" aria-labelledby="updateHeading"
    data-updates="<?= h(json_encode($updates, JSON_THROW_ON_ERROR)) ?>">
    <header>
        <h2 id="updateHeading">fileMagician updates</h2>
        <span id="updateState" role="status"></span>
    </header>
    <div class="options">
        <div>
            <div id="installedBuild">Installed · <?= h($buildInfo['label']) ?></div>
            <div role="status" aria-atomic="true">
                <strong id="updateResult"></strong>
                <div id="updateTime"></div>
                <div id="updateNotice"></div>
            </div>
            <div class="compactToolbar" id="updateActions" hidden>
                <a id="updateGuide" class="primary compactButton" target="_blank" rel="noopener noreferrer">Upgrade guide ↗</a>
                <a id="updateDownload" target="_blank" rel="noopener noreferrer">Save ZIP to device ↗</a>
            </div>
        </div>
        <div class="compactToolbar">
            <button type="button" class="primary compactButton" id="installUpdate" hidden>Install update</button>
            <a id="updateLogin" hidden>Sign in again</a>
            <button type="button" class="primary compactButton" id="checkUpdates">Check for updates</button>
            <a id="updateRelease" href="https://github.com/RN-Kushwaha/fileMagician/releases" target="_blank" rel="noopener noreferrer">Releases ↗</a>
        </div>
    </div>
</section>
    <?php
}
