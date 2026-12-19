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
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $setup ? 'Create account' : ($recover ? 'Reset password' : 'Sign in') ?> · fileMagician</title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars(publicAssetUrl('favicon-32x32.png')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= htmlspecialchars(publicAssetUrl('apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(publicAssetUrl('assets/css/style.css')) ?>">
</head>
<body class="login">
    <?php require __DIR__ . '/../Shared/php/appearance.php'; ?>
    <?php $title = $setup ? 'Create your account' : ($recover && $credentials ? 'Reset password' : 'Sign in'); ?>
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
            <div class="loginBrand"><img src="<?= htmlspecialchars(publicAssetUrl('favicon-512x512.png')) ?>" width="32" height="32" alt=""><span>file<strong>Magician</strong></span></div>
            <h1 id="loginTitle"><?= $title ?></h1>
            <?php if ($setup || $recoveryPath): ?>
                <p>Open this private file in your hosting file manager and copy <?= $recoveryPath ? 'the first line' : 'the code' ?>.</p>
                <code class="loginPath"><?= htmlspecialchars($setup ?? $recoveryPath) ?></code>
                <p class="loginHint">The code expires after 30 minutes.</p>
            <?php elseif ($recover && $credentials): ?>
                <p>This login is managed by server environment variables. Update <code>FILEMAGICIAN_PASSWORD_HASH</code> in your hosting settings and restart the app. For a temporary <code>make dev</code> login, restart the dev server to generate new credentials.</p>
            <?php elseif ($credentials): ?>
                <p>Open your workspace to manage and edit files.</p>
            <?php endif ?>
            <?php if ($error !== null): ?>
                <p role="alert"><?= htmlspecialchars($error) ?></p>
            <?php elseif ($passwordReset): ?>
                <p role="status">Password updated. Sign in with your new password.</p>
            <?php endif ?>
            <?php if ($setup || $recoveryPath || ($credentials && !$recover)): ?>
            <form method="post" action="<?= htmlspecialchars(authUrl($recoveryPath ? 'recover' : 'login')) ?>">
                <?php if ($back !== null): ?>
                    <input type="hidden" name="back" value="<?= htmlspecialchars($back) ?>">
                <?php endif ?>
                <?php if ($setup || $recoveryPath): ?>
                    <input type="hidden" name="token" value="<?= htmlspecialchars($_SESSION[$recoveryPath ? 'recovery' : 'setup']) ?>">
                    <label for="setupCode"><?= $recoveryPath ? 'Recovery code' : 'Setup code' ?></label>
                    <input id="setupCode" name="code" autocomplete="one-time-code" spellcheck="false" required autofocus>
                <?php endif ?>
                <?php if (!$recoveryPath): ?>
                    <label for="inputEmail">Email address</label>
                    <div class="loginField"><i data-auth-icon="mail"></i>
                        <input type="email" name="email" id="inputEmail" autocomplete="username" required <?= $setup ? '' : 'autofocus' ?>>
                    </div>
                <?php endif ?>
                <?php if ($setup && FileMagician\Storage\State::canChooseWorkspace()): ?>
                    <?php $workspaceMode = ($_POST['workspaceMode'] ?? '') === 'folder' ? 'folder' : 'site';
                    $workspaceFolder = is_string($_POST['workspaceFolder'] ?? null) ? substr($_POST['workspaceFolder'], 0, 2048) : ''; ?>
                    <?php require __DIR__ . '/../Settings/workspaceFields.php'; ?>
                <?php endif ?>
                <?php $new = $setup || $recoveryPath; ?>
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
                        <a href="<?= htmlspecialchars(authUrl('recover', $back)) ?>">Forgot password?</a>
                    </div>
                <?php endif ?>
                <button class="primary loginSubmit" name="<?= $setup ? 'create' : ($recoveryPath ? 'reset' : 'signin') ?>" value="y">
                    <?= $setup ? 'Create account' : ($recoveryPath ? 'Reset password' : 'Sign in') ?><i data-auth-icon="arrow"></i>
                </button>
            </form>
            <?php endif ?>
            <?php if ($recover && !$setup): ?><a class="loginBack" href="<?= htmlspecialchars(authUrl('login', $back)) ?>">Back to sign in</a><?php endif ?>
        </section>
    </main>
    <footer class="loginFooter"><a href="https://github.com/RN-Kushwaha/fileMagician" target="_blank" rel="noopener noreferrer"><i data-auth-icon="github"></i> fileMagician on GitHub</a></footer>
</body>
</html>
