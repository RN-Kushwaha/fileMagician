<?php
declare(strict_types=1);

/**
 * Choose between first-run setup and regular sign-in. Recheck the account under the
 * setup lock before rendering the form or accepting a new password.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

use FileMagician\Auth\Setup;
use FileMagician\Storage\State;

$error = null;
$setup = null;
$credentials = null;
$recover = ($_GET['recover'] ?? null) === '1';
$back = validateAuthBack($_POST['back'] ?? $_GET['back'] ?? null);
$recoveryPath = null;
try {
    $credentials = fileMagicianCredentials();
    if (fileMagicianSignedIn($credentials)) {
        header('Location: ' . ($back ?? './'));
        exit;
    }

    if ($credentials === null && !fileMagicianUsesEnvironment()) {
        $lock = State::lock('setup.lock');
        if (Setup::available()) {
            $setup = Setup::prepare();
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['browseWorkspace'])) {
                respond(static function () {
                    if (($error = Setup::verifyCode($_POST)) !== null) throw new RuntimeException($error, 403);
                    return State::workspaceFolders($_POST['workspaceFolder'] ?? '');
                });
            }
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
                $error = Setup::create($_POST);
                if ($error === null) {
                    header('Location: ' . authUrl('login', $back), true, 303);
                    exit;
                }
            }
        } else {
            $credentials = fileMagicianCredentials();
        }
        fclose($lock);
    }
    if (isset($_POST['browseWorkspace'])) {
        respond(static function () { throw new RuntimeException('Folder browsing during setup is unavailable.', 403); });
    }
    if ($credentials === null && $setup === null) {
        http_response_code(503);
        $error = 'Sign-in is disabled. Check the existing account settings in your hosting panel.';
    } elseif ($credentials !== null && $recover && !fileMagicianUsesEnvironment()) {
        $lock = State::lock('setup.lock');
        try {
            $credentials = fileMagicianCredentials();
            if (!$credentials) throw new RuntimeException('Account unavailable.');
            $recoveryPath = Setup::recovery($credentials);
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset'])) {
                $error = Setup::reset($credentials, $_POST);
                if ($error === null) {
                    header('Location: ' . authUrl('login', $back), true, 303);
                    exit;
                }
            }
        } finally {
            fclose($lock);
        }
    } elseif ($credentials !== null && isset($_POST['create'])) {
        http_response_code(409);
        $error = 'An account is already configured. Sign in to continue.';
    } elseif ($credentials !== null && isset($_POST['signin'])) {
        $error = fileMagicianLogin($credentials);
        if ($error === null) {
            header('Location: ' . ($back ?? './'));
            exit;
        }
    }
} catch (Throwable $e) {
    error_log($e->getMessage());
    FileMagician\Storage\Database::log('login', '', 503, '', 'Account or storage unavailable');
    http_response_code(503);
    $setup = null;
    $credentials = null;
    $recoveryPath = null;
    $error = 'Sign-in is disabled. Check the private account file and storage permissions.';
}

$passwordReset = !empty($_SESSION['passwordReset']);
unset($_SESSION['passwordReset']);
require __DIR__ . '/form.php';
