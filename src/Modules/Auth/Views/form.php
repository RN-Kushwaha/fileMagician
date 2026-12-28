<?php
declare(strict_types=1);

/**
 * Render the account form selected by the login handler. Setup shows the private code
 * location, and invalid configuration suppresses credential fields.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead(($setup ? 'Create account' : ($recover ? 'Reset password' : 'Sign in')) . ' · fileMagician', preload: assetUrl('assets/js/appearance.js')); ?>
</head>
<body class="login">
    <?php
    renderAppearance();
    $title = $setup ? 'Create your account' : ($recover && $credentials ? 'Reset password' : 'Sign in');
    ?>
    <main class="loginLayout">
        <div class="loginArt" aria-hidden="true">
            <div class="loginArtGrid"></div>
            <div class="loginWindow">
                <div class="loginWindowBar"><span></span><span></span><span></span></div>
                <div class="loginWindowBody">
                    <div class="loginFiles"><i data-auth-icon="folder"></i><i data-auth-icon="file"></i><i data-auth-icon="file"></i></div>
                    <div class="loginCode"><span></span><span></span><span></span><span></span></div>
                </div>
            </div>
            <span class="loginArtBadge loginArtCode"><i data-auth-icon="code"></i></span>
            <span class="loginArtBadge loginArtLock"><i data-auth-icon="shield"></i></span>
        </div>
        <section class="loginCard" aria-labelledby="loginTitle">
            <div class="loginBrand"><img src="<?= h(assetUrl('favicon-32x32.png')) ?>" srcset="<?= h(assetUrl('apple-touch-icon.png')) ?> 2x" width="32" height="32" alt=""><span>file<strong>Magician</strong></span></div>
            <h1 id="loginTitle"><?= $title ?></h1>
            <?php if ($setupCodeLocation !== null || $recoveryPath): ?>
                <p><?= defined('FM_LOCAL_DEV') ? 'On your computer, open this private folder.' : 'In your hosting file manager, open this private folder outside the site’s document root.' ?> Find the file whose name begins with <code><?= $recoveryPath ? 'recovery-code-' : 'setup-code-' ?></code> and copy <?= $recoveryPath ? 'the first line' : 'the code' ?>.</p>
                <code class="loginPath"><?= h($setupCodeLocation ?? $recoveryPath) ?></code>
                <p class="loginHint">The code expires after 30 minutes.</p>
                <?php if ($recoveryPath): ?><p>You can also use an unused backup code from account setup.</p><?php endif ?>
            <?php elseif ($recover && $credentials): ?>
                <p>This login uses configured credentials. Update <code>FM_PASSWORD_HASH</code> in the PHP environment or private configuration file, wherever the account is configured.</p>
            <?php elseif ($credentials): ?>
                <p>Open your workspace to manage and edit files.</p>
            <?php endif ?>
            <?php if ($setup): ?>
                <p>For optional settings, create <code class="loginPath"><?= h(\FileMagician\Core\Storage\State::configPath()) ?></code> outside the web root, then reload this page.</p>
            <?php endif ?>
            <?php if ($error !== null): ?>
                <p role="alert"><?= h($error) ?></p>
            <?php elseif ($passwordReset): ?>
                <p role="status">Password updated. Sign in with your new password.</p>
                <?php if ($backupCodeUsed): ?><p>After signing in, open <strong>Profile → Backup codes</strong> to check your remaining codes or create a fresh set.</p><?php endif ?>
            <?php endif ?>
            <?php if ($setup || $recoveryPath || ($credentials && !$recover)): ?>
            <form method="post" action="<?= h($reauthenticate ? routeUrl('login', ['reauth'=>'1']) : authUrl($recoveryPath ? 'recover' : 'login')) ?>">
                <?php if ($loginToken !== null): ?>
                    <input type="hidden" name="loginCsrf" value="<?= h($loginToken) ?>">
                <?php endif ?>
                <?php if ($back !== null): ?>
                    <input type="hidden" name="back" value="<?= h($back) ?>">
                <?php endif ?>
                <?php if ($setup || $recoveryPath): ?>
                    <input type="hidden" name="token" value="<?= h($_SESSION[$recoveryPath ? 'recovery' : 'setup']) ?>">
                <?php endif ?>
                <?php if ($setupCodeLocation !== null || $recoveryPath): ?>
                    <label for="setupCode"><?= $recoveryPath ? 'Recovery or backup code' : 'Setup code' ?></label>
                    <input id="setupCode" name="code" autocomplete="one-time-code" spellcheck="false" required autofocus>
                <?php endif ?>
                <?php if (!$recoveryPath): ?>
                    <label for="inputEmail">Email address</label>
                    <div class="loginField"><i data-auth-icon="mail"></i>
                        <input type="email" name="email" id="inputEmail" autocomplete="username" required <?= $setupCodeLocation === null ? 'autofocus' : '' ?>>
                    </div>
                <?php
                endif;
                if ($setup && \FileMagician\Core\Storage\State::canChooseWorkspace()) {
                    $workspaceMode = ($_POST['workspaceMode'] ?? '') === 'folder' ? 'folder' : 'site';
                    $workspaceFolder = is_string($_POST['workspaceFolder'] ?? null) ? substr($_POST['workspaceFolder'], 0, 2048) : '';
                    workspaceFields($workspaceMode, $workspaceFolder, setupPicker: true,
                        developmentHome: $developmentHome ?? null, setupCodeLocation: $setupCodeLocation);
                }
                $new = $setup || $recoveryPath;
                ?>
                <label for="inputPassword"><?= $recoveryPath ? 'New password' : 'Password' ?></label>
                <div class="loginField loginPassword"><i data-auth-icon="lock"></i>
                    <input type="password" name="password" id="inputPassword" required <?= $new
                        ? 'autocomplete="new-password" minlength="15" maxlength="72" aria-describedby="passwordHint"'
                        : 'autocomplete="current-password"' ?>>
                    <button type="button" data-show-password="inputPassword" aria-label="Show password" aria-pressed="false" hidden></button>
                </div>
                <?php if ($new): ?>
                    <small id="passwordHint">Use 15 or more characters, up to 72 bytes.</small>
                    <label for="confirmPassword">Confirm password</label>
                    <div class="loginField loginPassword"><i data-auth-icon="lock"></i>
                        <input type="password" name="confirm" id="confirmPassword" autocomplete="new-password" required>
                        <button type="button" data-show-password="confirmPassword" aria-label="Show confirmation password" aria-pressed="false" hidden></button>
                    </div>
                <?php else: ?>
                    <div class="loginOptions">
                        <label title="Stay signed in for up to 24 hours"><input type="checkbox" name="remember" value="1"> Remember me</label>
                        <a href="<?= h(authUrl('recover', $back)) ?>">Forgot password?</a>
                    </div>
                <?php endif ?>
                <button class="primary loginSubmit" name="<?= $setup ? 'create' : ($recoveryPath ? 'reset' : 'signin') ?>" value="y">
                    <?= $setup ? 'Create account' : ($recoveryPath ? 'Reset password' : 'Sign in') ?><i data-auth-icon="arrow"></i>
                </button>
            </form>
            <?php endif ?>
            <?php if ($recover && !$setup): ?><a class="loginBack" href="<?= h(authUrl('login', $back)) ?>">Back to sign in</a><?php endif ?>
        </section>
    </main>
    <?php renderAuthFooter(); ?>
</body>
</html>
