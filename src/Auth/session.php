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

use FileMagician\Storage\Config;
use FileMagician\Storage\Database;
use FileMagician\Storage\State;

$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$development = PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'], true);
if (!$secure && !$development) {
    httpResCode(403);
    exit('HTTPS required.');
}
if (!$development) ini_set('display_errors', '0');
umask(0077);
try {
    Config::load();
    if (!@date_default_timezone_set(Config::get('FILEMAGICIAN_TIMEZONE') ?: 'Asia/Kolkata')) {
        throw new RuntimeException('Invalid fileMagician timezone setting.');
    }
} catch (RuntimeException $error) {
    error_log($error->getMessage());
    header('Cache-Control: no-store');
    httpResCode(503);
    exit('Check the private fileMagician configuration file and its permissions.');
}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: SAMEORIGIN');
/** Extend the default policy for the terminal and project media where enabled. */
function fileMagicianPolicy(string $terminalOrigin = '', ?int $localTerminalPort = null, bool $httpsImages = false, bool $httpsMedia = false,
    bool $mapPreview = false, bool $socialPreview = false): void
{
    $frames = "'self'" . ($terminalOrigin === '' ? '' : ' ' . $terminalOrigin);
    if ($httpsMedia) $frames .= ' https://www.youtube-nocookie.com https://player.vimeo.com';
    if ($mapPreview) $frames .= ' https://www.openstreetmap.org';
    if ($socialPreview) $frames .= ' https://www.instagram.com https://platform.twitter.com';
    $connections = $localTerminalPort ? "; connect-src 'self' ws://127.0.0.1:$localTerminalPort" : '';
    $images = "'self' data: blob:" . ($httpsImages ? ' https:' : '');
    $media = $httpsMedia ? "; media-src 'self' https:" : '';
    header("Content-Security-Policy: default-src 'self'; base-uri 'none'; object-src 'none'; frame-ancestors 'self'; frame-src $frames; form-action 'self'; style-src 'self' 'unsafe-inline'; img-src $images; worker-src 'self' blob:$connections$media");
}
fileMagicianPolicy();
header('Cache-Control: no-store');
session_name('fm' . substr(hash('sha256', FM_PUBLIC), 0, 16));
if (!session_start([
    'cache_limiter' => '',
    'use_strict_mode' => true,
    'use_only_cookies' => true,
    'gc_maxlifetime' => max(Database::REMEMBER_LIFETIME, (int) ini_get('session.gc_maxlifetime')),
    'cookie_domain' => '',
    'cookie_lifetime' => 0,
    'cookie_secure' => $secure,
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
])) {
    httpResCode(503);
    exit('Session storage unavailable.');
}

function usesEnvAccount(): bool
{
    return Config::get('FILEMAGICIAN_EMAIL') !== false || Config::get('FILEMAGICIAN_PASSWORD_HASH') !== false;
}

/** Bind session validity to this installation, email and password hash so credential changes revoke access. */
function loginCredentials(): ?array
{
    $backupCodes = [];
    if (usesEnvAccount()) {
        $email = Config::get('FILEMAGICIAN_EMAIL');
        $hash = Config::get('FILEMAGICIAN_PASSWORD_HASH');
    } else {
        $path = State::directory() . '/account.json';
        if (is_link($path)) throw new RuntimeException('Invalid account path.');
        if (!file_exists($path)) return null;
        $account = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $email = $account['email'] ?? null;
        $hash = $account['hash'] ?? null;
        $stored = $account['backupCodes'] ?? [];
        if (is_array($stored)) {
            $backupCodes = array_values(array_filter(array_slice($stored,0,8),
                static fn($code) => is_string($code) && preg_match('/^[a-f0-9]{64}$/D',$code)));
        }
    }
    if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !is_string($hash) || !password_get_info($hash)['algo']) {
        return null;
    }
    return [
        'email' => $email,
        'hash' => $hash,
        'backupCodes' => $backupCodes,
        'sessionKey' => hash('sha256', FM_PUBLIC . "\0" . $email . "\0" . $hash),
    ];
}

function sessionToken(): string
{
    return hash('sha256', session_id());
}

function fileMagicianSessionWindow(): array
{
    $remembered = ($_SESSION['remembered'] ?? false) === true;
    $hardLimit = ($_SESSION['started'] ?? 0) + ($remembered ? Database::REMEMBER_LIFETIME : Database::SESSION_LIFETIME);
    $idleLimit = ($_SESSION['last'] ?? 0) + Database::IDLE_LIFETIME;
    $deadline = $remembered ? $hardLimit : min($idleLimit, $hardLimit);
    return ['deadline'=>$deadline, 'renewable'=>!$remembered && $idleLimit < $hardLimit];
}

function fileMagicianSessionScope(array $credentials): string
{
    return hash('sha256', $credentials['email'] . "\0" . State::workspace() . "\0" . State::workspaceVersion());
}

function fileMagicianSignedIn(?array $credentials, bool $renew = true): bool
{
    $now = time();
    $db = Database::open();
    if (!$credentials || ($_SESSION['auth'] ?? null) !== $credentials['sessionKey']
        || $now >= fileMagicianSessionWindow()['deadline']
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

function fileMagicianSessionStatus(): never
{
    $credentials = requireSignIn(sessionStatus:true);
    respond(static fn() => fileMagicianSessionWindow() + [
        'serverTime'=>time(), 'scope'=>fileMagicianSessionScope($credentials), 'csrf'=>csrfToken(),
    ]);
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
        httpResCode(429);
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
