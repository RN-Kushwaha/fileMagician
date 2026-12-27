<?php
declare(strict_types=1);

namespace FileMagician\Modules\Auth\Controllers;

use FileMagician\Core\Storage\Database;
use Throwable;

final class LogoutController
{
    public static function dispatch(): never
    {
        try {
            Database::open()?->run('DELETE FROM sessions WHERE token=?', [sessionToken()]);
        } catch (Throwable $error) {
            error_log($error->getMessage());
        }
        Database::log('logout');
        $_SESSION = [];
        $cookie = session_get_cookie_params();
        unset($cookie['lifetime']);
        setcookie(session_name(), '', ['expires' => 1] + $cookie);
        session_destroy();
        header('Location: ' . authUrl());
        exit;
    }
}
