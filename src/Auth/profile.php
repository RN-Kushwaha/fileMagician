<?php
declare(strict_types=1);

/** Show signed-in account details, browser appearance and workspace shortcuts. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$profileEmail = fileMagicianCredentials()['email'] ?? 'Account';
?>
<button type="button" id="profileButton" popovertarget="profileMenu" aria-controls="profileMenu"
        aria-expanded="false" aria-label="Profile">
    <i data-lucide="user-round" aria-hidden="true"></i>
</button>
<div id="profileMenu" class="menu" popover aria-label="Profile">
    <div class="profileIdentity">
        <span class="profileAvatar" aria-hidden="true"><i data-lucide="user-round"></i></span>
        <div class="profileAccount"><strong title="<?= htmlspecialchars($profileEmail) ?>"><?= htmlspecialchars($profileEmail) ?></strong>
            <small class="profileSession"><?= ($_SESSION['remembered'] ?? false) ? 'Remembered session' : 'Signed in' ?></small>
        </div>
    </div>
    <div class="profileAppearance">
        <?php $inlineAppearance = true; require __DIR__ . '/../Shared/appearance.php'; ?>
    </div>
    <div class="profileSection">
        <a id="databaseLink" hidden target="_blank" rel="noopener noreferrer">Database</a>
        <a id="terminalLink" hidden target="_blank" rel="noopener noreferrer">Host terminal</a>
        <button type="button" id="configureTools"><i data-lucide="external-link"></i>Connect hosting tools</button>
    </div>
    <form id="logoutForm" action="<?= htmlspecialchars(authUrl('logout')) ?>" method="post">
        <input type="hidden" name="csrf" value="<?= $_SESSION['csrf'] ?>">
        <button type="submit" class="danger"><i data-lucide="log-out"></i>Log out</button>
    </form>
</div>
