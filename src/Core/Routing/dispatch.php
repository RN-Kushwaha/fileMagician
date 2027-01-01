<?php
declare(strict_types=1);

/**
 * Resolve clean and query routes against the module registry before dispatch.
 * Login handles its own setup token. All signed-in writes share a CSRF check.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../autoload.php';
require __DIR__ . '/../Http/bootstrap.php';
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--workspace-jobs') {
    exit(\FileMagician\Core\Jobs\WorkspaceJobs::worker($argv));
}
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--check-updates') {
    exit(\FileMagician\Modules\Server\Services\UpdateCheck::scheduled());
}
if (PHP_SAPI==='cli' && ($argv[1] ?? '')==='--sqlite-read') {
    \FileMagician\Modules\Database\Services\SqliteReader::child();
}
if (PHP_SAPI==='cli' && ($argv[1] ?? '')==='--database-debug') {
    \FileMagician\Modules\Database\Services\ProcedureDebugger::run($argv);
}
if (PHP_SAPI==='cli' && ($argv[1] ?? '')==='--database-backups') {
    \FileMagician\Modules\Database\Repositories\BackupCatalog::worker();
}
if (PHP_SAPI==='cli' && ($argv[1] ?? '')==='--database-reports') {
    \FileMagician\Modules\Database\Repositories\ReportHistory::worker();
}
// Exercise the compiled entry and route registry without opening any client stores.
if (PHP_SAPI === 'cli' && defined('FM_PACKAGED') && ($argv[1] ?? '') === '--probe-update') {
    foreach (moduleRoutes() as $endpoint) {
        if (!is_callable([$endpoint['controller'], 'dispatch'])) exit(1);
    }
    echo PHP_VERSION_ID . ':' . FM_RELEASE_TAG . ':' . FM_ENTRY_HASH;
    exit;
}
require __DIR__ . '/../Security/session.php';
require __DIR__ . '/../../Shared/components.php';

$routes = moduleRoutes();
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$base = appBase();
if (!is_string($requestPath) || !str_starts_with($requestPath, '/')) {
    httpResCode(404); exit;
}
// Compare installation segments after decoding, while retaining the original
// encoded route so file names are decoded exactly once later.
$path = substr($requestPath, 1);
$basePath = trim($base, '/');
foreach ($basePath === '' ? [] : explode('/', $basePath) as $segment) {
    $slash = strpos($path, '/');
    if ($slash === false || rawurldecode(substr($path, 0, $slash)) !== rawurldecode($segment)) {
        httpResCode(404); exit;
    }
    $path = substr($path, $slash + 1);
}
if ($path !== '') {
    $config = routeConfig();
    $paths = array_flip($config['paths']);
    $filesPath = preg_quote($config['paths']['files'], '~');
    $readPaths = implode('|', array_map(static fn($value) => preg_quote($value, '~'), array_values($config['fileReads'])));
    if (($page = pagePath($path, $config)) !== null) {
        $route = $page['route'];
        $_GET = $page + $_GET;
    } elseif (preg_match('~^' . $filesPath . '/(' . $readPaths . ')(?:/(.*))?$~D', $path, $matches)) {
        $route = 'files';
        $_GET['operation'] = array_flip($config['fileReads'])[$matches[1]];
        $_GET['id'] = isset($matches[2]) && $matches[2] !== '' ? rawurldecode($matches[2]) : '#';
        unset($_GET['action']);
    } elseif (preg_match('~^' . $filesPath . '/([a-z_]+)$~D', $path, $matches)) {
        $route = 'files';
        $_GET['operation'] = $matches[1];
        unset($_GET['action']);
    } else {
        $route = $paths[$path] ?? null;
    }
    if ($route === 'recover') { $route = 'login'; $_GET['recover'] = '1'; }
    $_GET['route'] = $route;
} else {
    $route = $_GET['route'] ?? 'manager';
}
if ($route === 'imageNew') {
    $route = 'image';
    unset($_GET['image']);
}
if (!is_string($route) || !isset($routes[$route])) {
    if (!\defined('FM_PACKAGED')) {
        if (defined('FM_PRETTY_AUTH_ROUTES')) require __DIR__ . '/../../Shared/Views/notFound.php';
    }
    httpResCode(404);
    exit;
}

$endpoint = $routes[$route];
$controller = $endpoint['controller'];
requireMethod(...$endpoint['methods']);
// Keep the selected root stable throughout each request, including across sessions.
if ($route !== 'login' && isset($_SESSION['auth'])) {
    try {
        $exclusive = $_SERVER['REQUEST_METHOD'] === 'POST' && match ($route) {
            'updates' => ($_POST['action'] ?? '') === 'install',
            'releaseApi' => in_array($_POST['action'] ?? '', ['remove','publish','rollback'], true),
            'projects' => !isset($_POST['browseWorkspace']),
            'settings' => ($_GET['section'] ?? '') !== 'storage' && !isset($_POST['browseWorkspace']),
            default => false,
        };
        $workspaceConfigLock = FileMagician\Core\Storage\State::lock('workspace-config.lock', $exclusive);
        if (array_key_exists('project', $_GET) && $route !== 'projects') {
            FileMagician\Core\Configuration\Projects::select($_GET['project']);
        }
        if (isset($_GET['stage'])) {
            \FileMagician\Core\Storage\StageLocation::select($_GET['stage'], $route);
        }
    } catch (RuntimeException $error) {
        // A stale or revoked session must not reveal which projects or stages exist.
        requireActiveSession($route === 'session', false);
        respond(static function () use ($error) {
            if (in_array($error->getCode(), [403, 404, 409], true)) throw $error;
            throw new RuntimeException('Workspace configuration is unavailable.', 503);
        });
    }
}
if ($route !== 'login' && $route !== 'session') requireSignIn();
if ($_SERVER['REQUEST_METHOD'] === 'GET' && cleanRoutes()) {
    $redirect = pageRedirect($route, $path, $_GET);
    if ($redirect !== null) {
        header('Location: ' . $redirect);
        exit;
    }
}
$installationSettings = $route === 'settings'
    && ($_SERVER['REQUEST_METHOD'] === 'GET' || ($_GET['section'] ?? null) === 'backup');
if (FileMagician\Core\Configuration\Projects::id() === null
    && !$installationSettings
    && $endpoint['requiresProject']
    && FileMagician\Core\Configuration\Projects::managed()) {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $endpoint['redirectToProjects']) {
        header('Location: ' . routeUrl('projects'));
        exit;
    }
    respond(static function () { throw new RuntimeException('Choose an approved project first.', 403); });
}
if ($route === 'manager' && isset($_GET['review'])) header('X-FM-Review: 1');
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && $endpoint['writesProject']
    && FileMagician\Core\Configuration\Projects::mode() === 'readonly') {
    $databaseRead = $route === 'databaseApi' && in_array($_POST['operation'] ?? '',
        ['connections','tables','schema','structure','rows','query','rowForm','rowBlob','connection','objects','objectDetail',
            'exportData','downloadData','cancelTransfer','cancelQuery','sample','backupInfo','catalogColumns','compareMetadata','inventory','viewRows','health','access','activity','reportHistory','library'], true);
    $fileRead = $route === 'files' && in_array($_GET['operation'] ?? '',
        ['search_workspace','download_backup','verify_backup','job_start','job_status','job_step','job_cancel','job_download'],true);
    if (!$databaseRead && !$fileRead) {
        respond(static function () { throw new RuntimeException('This project is read-only.', 403); });
    }
}
if ($route === 'manager' || $route === 'image') FileMagician\Core\Storage\Database::log($route);
$controller::dispatch();
