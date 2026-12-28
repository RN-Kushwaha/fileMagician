<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$title = 'Save your backup codes';
$escape = static fn(string $value): string => h($value, ENT_QUOTES | ENT_SUBSTITUTE);
?>
<!doctype html>
<html lang="en">
<head>
    <?php renderPageHead($title . ' · fileMagician', touchIcon: false, preload: assetUrl('assets/js/appearance.js')); ?>
</head>
<body class="login backupCodesPage">
    <main class="loginLayout">
        <section class="loginCard" aria-labelledby="backupCodesTitle">
            <header class="backupCodesHeader">
                <div class="loginBrand"><img src="<?= $escape(assetUrl('favicon-32x32.png')) ?>" srcset="<?= $escape(assetUrl('apple-touch-icon.png')) ?> 2x" width="32" height="32" alt=""><span>file<strong>Magician</strong></span></div>
                <?php renderAppearance(); ?>
            </header>
            <h1 id="backupCodesTitle"><?= $escape($title) ?></h1>
            <?php backupCodeControls($backupCodes, setupBackupCodes: true, back: $back); ?>
        </section>
    </main>
    <?php renderAuthFooter(); ?>
</body>
</html>
