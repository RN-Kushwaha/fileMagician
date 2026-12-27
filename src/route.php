<?php
declare(strict_types=1);

/**
 * Map clean and query routes to a fixed set of handlers.
 * Static includes let the release builder inline exactly the same branches.
 * Login handles its own setup token. All signed-in writes share a CSRF check.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

require __DIR__ . '/autoload.php';
require __DIR__ . '/Shared/php/requests.php';
require __DIR__ . '/Shared/php/titlebarIcons.php';
require __DIR__ . '/Auth/session.php';
require __DIR__ . '/Shared/php/renderers.php';
require __DIR__ . '/Storage/notes.php';

$routes = [
    'settings' => [['GET','POST'], static function () {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['section'] ?? null) === 'backup') {
            require __DIR__ . '/Auth/backupCodeSettings.php';
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
            require __DIR__ . '/Settings/workspace.php';
        } else {
            require __DIR__ . '/Settings/content.php';
        }
    }],
    'server' => [['GET','POST'], static function () { require __DIR__ . '/Shared/php/server.php'; }],
    'source' => [['GET','POST'], static function () { require __DIR__ . '/SourceControl/handle.php'; }],
    'activity' => [['GET','POST'], static function () { require __DIR__ . '/Storage/handle.php'; }],
    'database' => [['GET'], static function () { require __DIR__ . '/Database/page.php'; }],
    'databaseApi' => [['POST'], static function () { require __DIR__ . '/Database/handle.php'; }],
    'projects' => [['GET','POST'], static function () { require __DIR__ . '/Settings/projects.php'; }],
    'notes' => [['GET','POST'], handleNotesRequest(...)],
    'builderDraft' => [['GET','POST'], handleNotesRequest(...)],
    'mail' => [['GET'], static function () { require __DIR__ . '/Mail/page.php'; }],
    'formInbox' => [['GET','POST'], static function () { require __DIR__ . '/Pages/inbox.php'; }],
    'builder' => [['GET'], static function () { require __DIR__ . '/Pages/builder.php'; }],
    'manager'  => [['GET'], static function () {
        if (($_GET['panel'] ?? '') === 'database') { header('Location: ' . routeUrl('database')); exit; }
        require __DIR__ . '/Files/manager.php';
    }],
    'login'    => [['GET', 'POST'], static function () { require __DIR__ . '/Auth/login.php'; }],
    'session'  => [['GET', 'POST'], static function () { fileMagicianSessionStatus(); }],
    'logout'   => [['POST'], static function () { require __DIR__ . '/Auth/logout.php'; }],
    'files'    => [['GET', 'POST'], static function () { require __DIR__ . '/Files/operations.php'; }],
    'download' => [['GET'], static function () { require __DIR__ . '/Files/download.php'; }],
    'uploads'  => [['GET', 'POST'], static function () { require __DIR__ . '/Uploads/handle.php'; }],
    'image'    => [['GET'], static function () {
        if (!isset($_GET['image']) && ($_GET['route'] ?? null) !== 'imageNew') {
            header('Location: ' . (pageReturnUrl($_GET) ?? routeUrl('imageNew')));
            exit;
        }
        require __DIR__ . '/Images/editor.php';
    }],
];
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
    $workspacePrefix = $config['workspaceItems'] . '/';
    $reviewPrefix = $config['reviewItems'] . '/';
    $imagePrefix = $config['paths']['image'] . '/';
    if (str_starts_with($path, $reviewPrefix)) {
        $item = decodeReviewItem(substr($path, strlen($reviewPrefix)));
        $route = $item === null ? null : 'manager';
        if ($item !== null) $_GET['review'] = $item;
    } elseif ($path === $config['paths']['imageNew']) {
        $route = 'imageNew';
    } elseif (str_starts_with($path, $imagePrefix)) {
        $item = decodeItem(substr($path, strlen($imagePrefix)));
        $route = $item === null ? null : 'image';
        if ($item !== null) $_GET['image'] = $item;
    } elseif (str_starts_with($path, $workspacePrefix)) {
        $item = decodeItem(substr($path, strlen($workspacePrefix)));
        $route = $item === null ? null : 'manager';
        if ($item !== null) $_GET['open'] = $item;
    } elseif (($section = pageSectionPath($path)) !== null) {
        [$route, $key, $value] = $section;
        $_GET[$key] = $value;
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
    if (defined('FM_PRETTY_AUTH_ROUTES') && !defined('FM_PACKAGED')) {
        require __DIR__ . '/Shared/php/notFound.php';
    }
    httpResCode(404);
    exit;
}

[$methods, $handle] = $routes[$route];
// Keep the selected root stable throughout each request, including across sessions.
if ($route !== 'login') {
    try {
        $workspaceConfigLock = FileMagician\Storage\State::lock('workspace-config.lock',
            $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($route, ['projects', 'settings'], true)
                && !isset($_POST['browseWorkspace']));
        if (array_key_exists('project', $_GET) && $route !== 'projects') {
            FileMagician\Storage\Projects::select($_GET['project']);
        }
    } catch (RuntimeException $error) {
        respond(static function () use ($error) {
            if (in_array($error->getCode(), [404, 409], true)) throw $error;
            throw new RuntimeException('Workspace configuration is unavailable.', 503);
        });
    }
}
requireMethod(...$methods);
if ($route !== 'login' && $route !== 'session') requireSignIn();
$installationSettings = $route === 'settings'
    && ($_SERVER['REQUEST_METHOD'] === 'GET' || ($_GET['section'] ?? null) === 'backup');
if (FileMagician\Storage\Projects::id() === null
    && !$installationSettings
    && in_array($route, ['manager','files','download','uploads','image','source','activity','server','settings','database','databaseApi','formInbox','mail'], true)
    && FileMagician\Storage\Projects::managed()) {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && in_array($route, ['manager','image','server','database','mail'], true)) {
        header('Location: ' . routeUrl('projects'));
        exit;
    }
    respond(static function () { throw new RuntimeException('Choose an approved project first.', 403); });
}
if ($route === 'manager' && isset($_GET['review'])) header('X-FileMagician-Review: 1');
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($route, ['files','uploads','source','activity','server','databaseApi','formInbox'], true)
    && FileMagician\Storage\Projects::mode() === 'readonly') {
    $databaseRead = $route === 'databaseApi' && in_array($_POST['operation'] ?? '',
        ['connections','tables','schema','structure','rows','query','rowForm','connection','objects','objectDetail'], true);
    $fileRead = $route === 'files' && in_array($_GET['operation'] ?? '',
        ['search_workspace','download_backup','verify_backup'],true);
    if (!$databaseRead && !$fileRead) {
        respond(static function () { throw new RuntimeException('This project is read-only.', 403); });
    }
}
if ($route === 'manager' || $route === 'image') FileMagician\Storage\Database::log($route);
$handle();
