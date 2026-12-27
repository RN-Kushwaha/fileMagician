<?php
declare(strict_types=1);

namespace FileMagician\Modules\Auth\Controllers;

use FileMagician\Modules\Auth\Services\Setup;
use RuntimeException;

final class BackupCodeController
{
    public static function dispatch(): void
    {
        if (!defined('FM_PUBLIC') || ($_SERVER['HTTP_X_FILEMAGICIAN_VIEW'] ?? '') !== 'backup-codes') {
            http_response_code(404);
            exit;
        }

        $account = loginCredentials();
        if (!$account) { httpResCode(404); exit; }
        $environmentManaged = usesEnvAccount();
        $recent = ($_SESSION['started'] ?? 0) >= time() - 300;
        $error = null;
        if ($environmentManaged) {
            httpResCode(403);
            $error = 'This sign-in is managed by the server configuration.';
        } elseif (!$recent) {
            httpResCode(403);
            $error = 'Sign in again before changing your backup codes.';
        } else {
            try {
                if (($_POST['action'] ?? null) !== 'replace') throw new RuntimeException('Choose a backup-code action.',400);
                $backupCodes = Setup::replaceBackupCodes($_SESSION['auth'],$_POST['revision'] ?? null);
            } catch (RuntimeException $exception) {
                if (!in_array($exception->getCode(),[400,403,409],true)) throw $exception;
                httpResCode($exception->getCode());
                $error = $exception->getMessage();
                $account = loginCredentials() ?? $account;
            }
        }
        $remaining = count($account['backupCodes']);
        header('X-FileMagician-View: backup-codes');
        backupCodeControls($backupCodes ?? null, error: $error, environmentManaged: $environmentManaged,
            remaining: $remaining, recent: $recent, account: $account);
    }
}
