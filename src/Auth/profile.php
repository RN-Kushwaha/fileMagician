<?php
declare(strict_types=1);

/** Show signed-in account details, browser appearance and workspace shortcuts. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderProfile(): void
{
    $profileEmail = loginCredentials()['email'] ?? 'Account';
    ?>
<button type="button" id="profileButton" popovertarget="profileMenu" aria-controls="profileMenu"
        aria-expanded="false" aria-label="Profile">
    <?= titlebarIcon('user-round') ?>
</button>
<div id="profileMenu" class="menu" popover aria-label="Profile">
    <div class="profileIdentity">
        <span class="profileAvatar" aria-hidden="true"><i data-lucide="user-round"></i></span>
        <div class="profileAccount"><strong title="<?= h($profileEmail) ?>"><?= h($profileEmail) ?></strong>
            <small class="profileSession"><?= ($_SESSION['remembered'] ?? false) ? 'Remembered session' : 'Signed in' ?></small>
        </div>
    </div>
    <div class="profileAppearance">
        <?php renderAppearance(inlineAppearance: true); ?>
    </div>
    <div class="profileSection">
        <a data-open-backup-codes href="<?= h(routeUrl('manager', ['settings'=>'backup']), ENT_QUOTES) ?>">Backup codes</a>
    </div>
    <form id="logoutForm" action="<?= h(authUrl('logout')) ?>" method="post">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <button type="submit" class="danger"><i data-lucide="log-out"></i>Log out</button>
    </form>
</div>
    <?php
}
