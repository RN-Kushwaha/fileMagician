<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$buildInfo = FileMagician\Server\BuildInfo::current();
?>
<footer id="metadata" aria-label="Workspace status">
    <div class="footerStatus"><span id="details" title="<?= htmlspecialchars($statusLabel ?? '') ?>"><?= htmlspecialchars($statusLabel ?? '') ?></span><span id="line"></span></div>
    <?php if (!empty($statusShowZoom)): ?>
        <?php require __DIR__ . '/../../Images/zoom.php'; ?>
    <?php endif ?>
    <div class="footerEnd">
        <nav class="footerLinks" aria-label="About fileMagician">
            <span class="appVersion" data-build-kind="<?= htmlspecialchars($buildInfo['kind']) ?>" title="<?= htmlspecialchars($buildInfo['hint']) ?>" aria-label="<?= htmlspecialchars($buildInfo['hint']) ?>"><?= htmlspecialchars($buildInfo['label']) ?></span>
            <a href="https://www.buymeacoffee.com/RNkushwaha" target="_blank" rel="noopener noreferrer" title="Support fileMagician">Buy me a coffee</a>
        </nav>
        <div class="footerBrand"><span title="Copyright information">Copyright ©</span><a href="https://github.com/RN-Kushwaha/fileMagician" target="_blank" rel="noopener noreferrer" aria-label="fileMagician repository" title="Open the fileMagician repository"><img src="<?= htmlspecialchars(publicAssetUrl('images/logo.png')) ?>" width="1024" height="280" alt=""></a></div>
    </div>
</footer>
