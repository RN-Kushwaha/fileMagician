<?php
declare(strict_types=1);

/**
 * Enforce transport and cookie settings, resolve account credentials and track session
 * lifetime. A shared failure counter throttles sign-in across browsers.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

use FileMagician\Storage\Database;
use FileMagician\Storage\State;

$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$development = PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'], true);
if (!$secure && !$development) {
    http_response_code(403);
    exit('HTTPS required.');
}
if (!$development) ini_set('display_errors', '0');
umask(0077);
date_default_timezone_set(getenv('FILEMAGICIAN_TIMEZONE') ?: 'Asia/Kolkata');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: SAMEORIGIN');
/** Allow the manager to add one validated terminal origin alongside local PDF previews. */
function fileMagicianPolicy(string $terminalOrigin = '', ?int $localTerminalPort = null): void
{
    $frames = "'self'" . ($terminalOrigin === '' ? '' : ' ' . $terminalOrigin);
    $connections = $localTerminalPort ? "; connect-src 'self' ws://127.0.0.1:$localTerminalPort" : '';
    header("Content-Security-Policy: default-src 'self'; base-uri 'none'; object-src 'none'; frame-ancestors 'self'; frame-src $frames; form-action 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; worker-src 'self' blob:$connections");
}
fileMagicianPolicy();
session_name('fm' . substr(hash('sha256', FM_PUBLIC), 0, 16));
session_start([
    'use_strict_mode' => true,
    'use_only_cookies' => true,
    'gc_maxlifetime' => max(Database::REMEMBER_LIFETIME, (int) ini_get('session.gc_maxlifetime')),
    'cookie_secure' => $secure,
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
]);
header('Cache-Control: no-store');

function fileMagicianUsesEnvironment(): bool
{
    return getenv('FILEMAGICIAN_EMAIL') !== false || getenv('FILEMAGICIAN_PASSWORD_HASH') !== false;
}

/** Bind session validity to this installation, email and password hash so credential changes revoke access. */
function fileMagicianCredentials(): ?array
{
    if (fileMagicianUsesEnvironment()) {
        $email = getenv('FILEMAGICIAN_EMAIL');
        $hash = getenv('FILEMAGICIAN_PASSWORD_HASH');
    } else {
        $path = State::directory() . '/account.json';
        if (is_link($path)) throw new RuntimeException('Invalid account path.');
        if (!file_exists($path)) return null;
        $account = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $email = $account['email'] ?? null;
        $hash = $account['hash'] ?? null;
    }
    if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !is_string($hash) || !password_get_info($hash)['algo']) {
        return null;
    }
    return [
        'email' => $email,
        'hash' => $hash,
        'sessionKey' => hash('sha256', FM_PUBLIC . "\0" . $email . "\0" . $hash),
    ];
}

function sessionToken(): string
{
    return hash('sha256', session_id());
}

function fileMagicianSignedIn(?array $credentials, bool $renew = true): bool
{
    $now = time();
    $db = Database::open();
    $remember = ($_SESSION['remembered'] ?? false) === true;
    $expired = $remember ? $now - ($_SESSION['started'] ?? 0) >= Database::REMEMBER_LIFETIME
        : $now - ($_SESSION['last'] ?? 0) >= 900 || $now - ($_SESSION['started'] ?? 0) >= 28800;
    if (!$credentials || ($_SESSION['auth'] ?? null) !== $credentials['sessionKey']
        || $expired
        || ($_SESSION['indexed'] ?? false) !== (bool)$db) {
        unset($_SESSION['auth'], $_SESSION['started'], $_SESSION['last'], $_SESSION['csrf']);
        return false;
    }
    $session = [sessionToken(), $credentials['sessionKey'], $now, $now, $now];
    if ($db) {
        $valid = $renew
            ? $db->run('UPDATE sessions SET seen=? WHERE token=? AND account=? AND (' . Database::SESSION_VALID . ')', [$now, ...$session])->rowCount()
            : $db->value('SELECT 1 FROM sessions WHERE token=? AND account=? AND (' . Database::SESSION_VALID . ')', $session);
        if (!$valid) {
            unset($_SESSION['auth'], $_SESSION['started'], $_SESSION['last'], $_SESSION['csrf']);
            return false;
        }
    }
    if (!$renew) return true;
    $_SESSION['last'] = $now;
    return true;
}

function fileMagicianLogin(array $credentials): ?string
{
    // Keep the short throttle window portable across both modes.
    $file = State::lock('login.json');
    $db = Database::open();
    $now = time();
    $attempts = json_decode(stream_get_contents($file) ?: '[]', true, flags: JSON_THROW_ON_ERROR);
    $attempts = array_values(array_filter($attempts, fn($at) => $at > $now - 300));
    if (count($attempts) >= 5) {
        header('Retry-After: ' . ($attempts[0] + 300 - $now));
        http_response_code(429);
        Database::log('login', '', 429, '', 'Rate limited');
        return 'Too many attempts. Try again in a few minutes.';
    }
    $password = $_POST['password'] ?? '';
    $ok = is_string($password) && strlen($password) <= 4096
        && password_verify($password, $credentials['hash'])
        && ($_POST['email'] ?? null) === $credentials['email'];
    $attempts[] = $now;
    $data = json_encode($ok ? [] : $attempts, JSON_THROW_ON_ERROR);
    rewind($file);
    if (!ftruncate($file, 0) || fwrite($file, $data) !== strlen($data) || !fflush($file)) {
        throw new RuntimeException('Cannot record sign-in attempt.');
    }
    if (!$ok || !session_regenerate_id(true)) {
        Database::log('login', '', 401, '', 'Invalid credentials');
        return 'Invalid email or password.';
    }
    $remember = ($_POST['remember'] ?? '') === '1';
    if ($db) {
        $db->prune();
        $db->run('INSERT INTO sessions(token,account,started,seen,ip,device,remembered) VALUES(?,?,?,?,?,?,?)',
            [sessionToken(), $credentials['sessionKey'], $now, $now, $_SERVER['REMOTE_ADDR'] ?? '',
             preg_replace('/[^ -~]/', '?', substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200)), (int)$remember]);
    }
    $_SESSION = ['indexed'=>(bool)$db, 'auth' => $credentials['sessionKey'], 'csrf' => bin2hex(random_bytes(32)),
        'last' => $now, 'started' => $now, 'remembered' => $remember];
    if ($remember) {
        $cookie = session_get_cookie_params();
        unset($cookie['lifetime']);
        setcookie(session_name(), session_id(), ['expires' => $now + Database::REMEMBER_LIFETIME] + $cookie);
    }
    Database::log('login');
    return null;
}
