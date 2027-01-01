<?php
declare(strict_types=1);

/** Shared session, CSRF, method and response helpers. */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

use FileMagician\Core\Storage\Database;
use FileMagician\Modules\Files\Services\Workspace;

function h(string $value, int $flags = ENT_QUOTES | ENT_SUBSTITUTE, ?string $encoding = null): string
{
    return htmlspecialchars($value, $flags, $encoding);
}

function httpResCode(int $code = 0): int|bool
{
    return http_response_code($code);
}

/** Keep browser shortcuts separate across installations, workspaces and accounts. */
function browserShortcutScope(): string
{
    if (Database::open()?->users()) return '';
    return hash('sha256', FM_PUBLIC . "\0" . workspace()->path('/') . "\0" . loginCredentials()['email']);
}

function requireActiveSession(bool $sessionStatus, bool $renew, ?array $credentials = null): array
{
    try {
        $credentials ??= loginCredentials();
        $valid = fileMagicianSignedIn($credentials, $renew);
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $valid = false;
    }
    if (!$valid) {
        unset($_SESSION['auth'], $_SESSION['csrf']);
        if ($sessionStatus) {
            respond(static function () { throw new RuntimeException('Session expired. Sign in again to resume.', 401); });
        }
        $back = $_SERVER['REQUEST_METHOD'] === 'GET' ? pageReturnUrl($_GET) : null;
        header('Location: ' . authUrl('login', $back));
        exit;
    }

    return $credentials;
}

function requireSignIn(bool $sessionStatus = false): array
{
    $write = $_SERVER['REQUEST_METHOD'] === 'POST';
    $credentials = requireActiveSession($sessionStatus, !$write && !$sessionStatus);
    if ($write) {
        requireCsrf();
        requireActiveSession($sessionStatus, true, $credentials);
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    return $credentials;
}

function requireMethod(string ...$allowed): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'], $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        httpResCode(405);
        exit;
    }
}

function csrfToken(): string
{
    $version = FileMagician\Core\Storage\State::workspaceVersion();
    return $version === '' ? $_SESSION['csrf'] : hash_hmac('sha256', $version, $_SESSION['csrf']);
}

function requireCsrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? null;
    if (!isset($_SESSION['csrf']) || !is_string($token) || !hash_equals(csrfToken(), $token)) {
        Database::log('denied', '', 403, '', 'Invalid request token');
        httpResCode(403);
        if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error'=>'Reload this page before making changes.']);
        }
        exit;
    }
}

function workspace(): Workspace
{
    static $workspace;
    return $workspace ??= Workspace::configured();
}

function respond(callable $action, bool $compress = false): never
{
    header('Content-Type: application/json; charset=utf-8');
    try {
        $result = $action();
        if ($result instanceof \FileMagician\Core\Http\PreviewResponse) {
            $result->send();
            exit;
        }
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        unset($result);
        if ($compress) \FileMagician\Core\Http\FolderResponse::send($json);
        else echo $json;
    } catch (Throwable $error) {
        $status = $error instanceof RuntimeException && in_array($error->getCode(), [400, 401, 403, 404, 409, 410, 413, 415, 428, 429, 503, 507], true)
            ? $error->getCode() : 500;
        if ($status === 500) {
            error_log($error->getMessage());
        }
        $route = $_GET['route'] ?? '';
        $op = $_GET['operation'] ?? '';
        $action = in_array($op, ['save_content','save_image','get_content','get_node','create_node','rename_node',
            'delete_node','move_node','copy_node','extract','compress'], true) ? $op : $route;
        $id = $route === 'files' ? ($_POST['id'] ?? $_GET['id'] ?? '') : '';
        Database::log($action, is_string($id) ? $id : '', $status, '', $status === 500 ? 'Internal error' : $error->getMessage());
        httpResCode($status);
        echo json_encode(['error' => $status === 500 ? 'File operation failed.' : $error->getMessage()]);
    }
    exit;
}
