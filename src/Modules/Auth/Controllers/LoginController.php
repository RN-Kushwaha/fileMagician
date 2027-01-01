<?php
declare(strict_types=1);

namespace FileMagician\Modules\Auth\Controllers;

use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\State;
use FileMagician\Modules\Auth\Services\Setup;
use RuntimeException;
use Throwable;

final class LoginController
{
    public static function dispatch(): void
    {
        $error = null;
        $setup = false;
        $setupCodeLocation = null;
        $credentials = null;
        $recover = ($_GET['recover'] ?? null) === '1';
        $reauthenticate = !$recover && ($_GET['reauth'] ?? null) === '1';
        $loginToken = null;
        $back = validateAuthBack($_POST['back'] ?? $_GET['back'] ?? null);
        $recoveryPath = null;
        $backupCodes = [];
        try {
            $credentials = loginCredentials();
            if (fileMagicianSignedIn($credentials, !$reauthenticate && $_SERVER['REQUEST_METHOD'] === 'GET') && !$reauthenticate) {
                header('Location: ' . ($back ?? './'));
                exit;
            }

            if ($credentials === null && !usesEnvAccount()) {
                $lock = State::lock('setup.lock');
                if (Setup::available()) {
                    $setupCodeLocation = Setup::prepare();
                    $setup = true;
                    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['browseWorkspace'])) {
                        respond(static function () {
                            if (($error = Setup::authorize($_POST)) !== null) throw new RuntimeException($error, 403);
                            return State::workspaceFolders($_POST['workspaceFolder'] ?? '');
                        });
                    }
                    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
                        $error = Setup::create($_POST,$backupCodes);
                        if ($error === null) {
                            fclose($lock);
                            httpResCode(201);
                            require __DIR__ . '/../Views/backupCodes.php';
                            exit;
                        }
                    }
                } else {
                    $credentials = loginCredentials();
                }
                fclose($lock);
            }
            if (isset($_POST['browseWorkspace'])) {
                respond(static function () { throw new RuntimeException('Folder browsing during setup is unavailable.', 403); });
            }
            if ($credentials !== null && !$recover) $loginToken = $_SESSION['loginCsrf'] ??= bin2hex(random_bytes(32));
            if ($credentials === null && !$setup) {
                httpResCode(503);
                $error = 'Sign-in is disabled. Check the existing account settings in your hosting panel.';
            } elseif ($credentials !== null && $recover && !usesEnvAccount()) {
                $lock = State::lock('setup.lock');
                try {
                    $credentials = loginCredentials();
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
                httpResCode(409);
                $error = 'An account is already configured. Sign in to continue.';
            } elseif ($loginToken !== null && isset($_POST['signin'])) {
                $submitted = $_POST['loginCsrf'] ?? null;
                if (!is_string($submitted) || !hash_equals($loginToken, $submitted)) {
                    httpResCode(403);
                    $error = 'Refresh the sign-in page and try again.';
                } else {
                    $error = fileMagicianLogin($credentials);
                    if ($error === null) {
                        header('Location: ' . ($back ?? './'));
                        exit;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log($e->getMessage());
            Database::log('login', '', 503, '', 'Account or storage unavailable');
            httpResCode(503);
            $setup = false;
            $setupCodeLocation = null;
            $credentials = null;
            $recoveryPath = null;
            $error = 'Sign-in is disabled. Check the configured account storage, PHP extensions and private directory permissions.';
        }

        $passwordReset = !empty($_SESSION['passwordReset']);
        $backupCodeUsed = !empty($_SESSION['backupCodeUsed']);
        unset($_SESSION['passwordReset'],$_SESSION['backupCodeUsed']);
        require __DIR__ . '/../Views/form.php';
    }
}
