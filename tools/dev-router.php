<?php
declare(strict_types=1);

/**
 * Route human-readable URLs on the local server. The optional terminal bridge
 * uses a separate endpoint to validate the browser's session and CSRF token.
 */
$devPort = getenv('FILEMAGICIAN_DEV_PORT') ?: ($_SERVER['SERVER_PORT'] ?? '8000');
$host = $_SERVER['HTTP_HOST'] ?? '';
$bridgeHost = $host === '127.0.0.1:' . $devPort;
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || (!$bridgeHost && $host !== 'localhost:' . $devPort)) {
    http_response_code(403);
    exit;
}
define('FM_LOCAL_DEV', true);

$port = (int) getenv('FILEMAGICIAN_DEV_TERMINAL_PORT');
$secret = getenv('FILEMAGICIAN_DEV_TERMINAL_SECRET') ?: '';
if ($bridgeHost && $port >= 1024 && $port <= 65535 && $secret) {
    define('FM_LOCAL_TERMINAL_PORT', $port);
}

$path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
if ($path !== '/_dev/terminal-auth') {
    define('FM_PRETTY_AUTH_ROUTES', true);
    $recover = ($_GET['recover'] ?? null) === '1';
    $back = $_GET['back'] ?? null;
    $backQuery = is_string($back) && strlen($back) <= 8192 ? '?back=' . rawurlencode($back) : '';
    if ($path === '/auth/login') {
        header('Location: ' . ($recover ? '/forgot-password' : '/login') . $backQuery, true, 307);
        exit;
    }
    if ($path === '/login' && $recover && $_SERVER['REQUEST_METHOD'] === 'GET') {
        header('Location: /forgot-password' . $backQuery);
        exit;
    }

    $public = realpath(__DIR__ . '/../public');
    $decodedPath = rawurldecode($path);
    $file = str_contains($decodedPath, "\0") ? false : realpath($public . $decodedPath);
    if (in_array($path, ['/favicon.ico', '/favicon-32x32.png', '/favicon-512x512.png', '/apple-touch-icon.png', '/images/logo.png'], true) || ($file && str_starts_with($path, '/assets/')
        && str_starts_with($file, $public . '/assets/') && is_file($file)
        && preg_match('/\.(css|js|png|jpe?g|gif|avif|ico|svg|mp4|ogv|webm|webp|woff2)$/iD', $file))) return false;
    // Missing assets get plain 404s; all application routes use the dispatcher.
    if (!str_starts_with($path, '/api/') && !str_starts_with($path, '/files/') && !str_starts_with($path, '/review/') && !str_starts_with($path, '/image/') && ($decodedPath === '/assets'
        || str_starts_with($decodedPath, '/assets/')
        || preg_match('~\.(?:avif|bmp|css|gif|ico|jpe?g|js|json|map|mjs|mp[34]|ogg|otf|pdf|png|svg|ttf|wasm|webm|webp|woff2?)$~iD', $decodedPath))) {
        header_remove('X-Powered-By');
        header('Content-Type: text/plain; charset=UTF-8');
        http_response_code(404);
        exit;
    }
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    unset($_SERVER['PATH_INFO']);
    require __DIR__ . '/../public/index.php';
    exit;
}

if (!defined('FM_LOCAL_TERMINAL_PORT') || $_SERVER['REQUEST_URI'] !== '/_dev/terminal-auth'
    || $_SERVER['REQUEST_METHOD'] !== 'POST'
    || !hash_equals($secret, $_SERVER['HTTP_X_FILEMAGICIAN_BRIDGE'] ?? '')) {
    http_response_code(404);
    exit;
}

define('FM_PUBLIC', realpath(__DIR__ . '/../public'));
require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/../src/Core/Http/bootstrap.php';
require __DIR__ . '/../src/Core/Security/session.php';
if (FileMagician\Core\Configuration\Projects::enabled()) {
    http_response_code(403);
    exit;
}
if (FileMagician\Core\Storage\State::canChooseWorkspace()) {
    $workspaceConfigLock = FileMagician\Core\Storage\State::lock('workspace-config.lock', false);
}
$renew = ($_SERVER['HTTP_X_FILEMAGICIAN_RENEW'] ?? '') === '1';
if (!isset($_SESSION['csrf']) || !hash_equals(csrfToken(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')
    || !fileMagicianSignedIn(loginCredentials(), $renew)) {
    http_response_code(403);
    exit;
}

session_write_close();
header('Content-Type: application/json');
echo json_encode(['directory' => workspace()->path('/')], JSON_THROW_ON_ERROR);
