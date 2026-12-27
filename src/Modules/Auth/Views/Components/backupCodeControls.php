<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function backupCodeControls(?array $backupCodes = null, bool $setupBackupCodes = false, ?string $back = null,
    ?string $error = null, bool $environmentManaged = false, int $remaining = 0, bool $recent = false, ?array $account = null): void
{
    $showCodes = $backupCodes !== null;
    $backupDrawerUrl = routeUrl('manager', ['settings'=>'backup']);
    $escape = static fn(string $value): string => h($value, ENT_QUOTES | ENT_SUBSTITUTE);
    ?>
<div class="backupCodesContent" data-backup-content>
    <?php if ($showCodes): ?>
        <?php if (!$setupBackupCodes): ?><h2 tabindex="-1">Save your backup codes</h2><?php endif ?>
        <p>Each code can reset your password once through <strong>Forgot password?</strong> Save them offline or in a password manager. They’re shown only once.</p>
        <label for="setupBackupCodes">One-time backup codes</label>
        <textarea id="setupBackupCodes" readonly rows="8" spellcheck="false"><?= $escape(implode("\n", $backupCodes)) ?></textarea>
        <div class="backupCodesActions" data-backup-tools <?= $setupBackupCodes ? 'hidden' : '' ?>>
            <button type="button" data-backup-copy>Copy codes</button>
            <button type="button" data-backup-download>Download text file</button>
        </div>
        <p class="backupCodesFeedback" role="status" data-backup-status></p>
        <div class="backupCodesActions<?= $setupBackupCodes ? ' backupCodesContinueRow' : '' ?>">
            <?php if (!$setupBackupCodes): ?>
                <a class="primary" data-settings="backup" href="<?= $escape($backupDrawerUrl) ?>">Back to backup codes</a>
            <?php else: ?>
                <label class="backupCodesConfirm" data-backup-confirm hidden><input type="checkbox">I’ve copied or saved my backup codes</label>
                <button type="button" class="primary" data-backup-continue="<?= $escape(authUrl('login', $back)) ?>" disabled hidden>Continue to login <i data-auth-icon="arrow"></i></button>
                <noscript><p>Enable JavaScript to copy or download the codes and continue.</p></noscript>
            <?php endif ?>
        </div>
    <?php else: ?>
        <?php if ($error !== null): ?><p role="alert" tabindex="-1"><?= $escape($error) ?></p><?php endif ?>
        <?php if ($environmentManaged): ?>
            <div class="backupCodesStatus">
                <h2>Server-managed sign-in</h2>
                <p>This sign-in uses credentials from the server configuration.</p>
                <p>To recover access, update the password hash in your server configuration.</p>
            </div>
        <?php else: ?>
            <div class="backupCodesStatus">
                <h2><?= $remaining ?> <?= $remaining === 1 ? 'code' : 'codes' ?> remaining</h2>
                <p>Each backup code can reset your password once. Store your codes offline or in a password manager.</p>
            </div>
            <?php if (!$recent): ?>
                <div class="backupCodesActions">
                    <a class="primary" data-backup-reauth href="<?= $escape(routeUrl('login', ['reauth'=>'1', 'back'=>$backupDrawerUrl])) ?>">Sign in again to manage backup codes</a>
                </div>
            <?php else: ?>
                <form data-backup-form method="post" action="<?= $escape(routeUrl('settings', ['section'=>'backup'])) ?>">
                    <input type="hidden" name="action" value="replace">
                    <input type="hidden" name="csrf" value="<?= $escape(csrfToken()) ?>">
                    <input type="hidden" name="revision" value="<?= $escape(FileMagician\Modules\Auth\Services\Setup::backupRevision($account)) ?>">
                    <?php if ($remaining): ?><p>Replacing the set invalidates all remaining codes.</p><?php endif ?>
                    <div class="backupCodesActions">
                        <button type="submit" class="primary" data-backup-submit><?= $remaining ? 'Replace backup codes' : 'Generate backup codes' ?></button>
                    </div>
                    <p role="alert" data-backup-error hidden></p>
                </form>
            <?php endif ?>
        <?php endif ?>
    <?php endif ?>
</div>
    <?php
}
