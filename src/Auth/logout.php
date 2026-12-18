<?php
declare(strict_types=1);

/**
 * End a signed-in session after the router verifies the POST and CSRF token. Expire the
 * browser cookie before redirecting to sign-in.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
use FileMagician\Storage\Database;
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
