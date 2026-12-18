<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$assetBase = htmlspecialchars(appBase());
$buildInfo = FileMagician\Server\BuildInfo::current();
?>
<footer id="metadata" aria-label="Workspace status">
    <div class="footerStatus"><span id="details"><?= htmlspecialchars($statusLabel ?? '') ?></span><span id="line"></span></div>
    <nav class="footerLinks" aria-label="About fileMagician">
        <span class="appVersion" data-build-kind="<?= htmlspecialchars($buildInfo['kind']) ?>" title="<?= htmlspecialchars($buildInfo['hint']) ?>" aria-label="<?= htmlspecialchars($buildInfo['hint']) ?>"><?= htmlspecialchars($buildInfo['label']) ?></span>
        <a href="https://www.buymeacoffee.com/RNkushwaha" target="_blank" rel="noopener noreferrer">Buy me a coffee</a>
    </nav>
    <div class="footerBrand"><span>Copyright ©</span><a href="https://github.com/RN-Kushwaha/fileMagician" target="_blank" rel="noopener noreferrer" aria-label="fileMagician repository"><picture><source media="(max-width: 600px)" srcset="<?= $assetBase ?>favicon.ico"><img src="<?= $assetBase ?>assets/images/logo.png" alt=""></picture></a></div>
</footer>
