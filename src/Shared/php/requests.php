<?php
declare(strict_types=1);

/**
 * Share route guards, the request-scoped workspace and JSON responses across handlers.
 * Unexpected errors go to the server log so clients do not receive internal paths.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

use FileMagician\Files\Workspace;
use FileMagician\Storage\Database;

/** Clean URLs are enabled by the supplied rewrite rules or the local router. */
function cleanRoutes(): bool
{
    return defined('FM_PRETTY_AUTH_ROUTES') || ($_SERVER['FM_CLEAN_ROUTES'] ?? $_SERVER['REDIRECT_FM_CLEAN_ROUTES'] ?? '') === '1';
}

function appBase(): string
{
    $directory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    return rtrim(implode('/', array_map('rawurlencode', explode('/', $directory))), '/') . '/';
}

/** Packaged assets have immutable URLs. Development assets stay at their usual paths. */
function assetDirectory(): string
{
    return defined('FM_BUILD_ID') ? 'assets/' . FM_BUILD_ID . '/' : 'assets/';
}

function publicAssetUrl(string $path): string
{
    if (defined('FM_BUILD_ID')) {
        $path = assetDirectory() . (str_starts_with($path, 'assets/') ? substr($path, 7) : $path);
    }
    return appBase() . $path;
}

/** Route paths and readable file operations are shared with the browser. */
function routeConfig(): array
{
    return [
        'paths' => ['manager'=>'', 'login'=>'login', 'recover'=>'forgot-password', 'logout'=>'logout',
            'settings'=>'api/settings', 'server'=>'server', 'image'=>'image', 'files'=>'api/files', 'uploads'=>'api/uploads',
            'download'=>'api/download', 'activity'=>'api/activity', 'source'=>'api/source', 'database'=>'database', 'databaseApi'=>'api/database'],
        'fileReads' => ['get_node'=>'node', 'get_content'=>'content'],
        'workspaceItems' => 'files',
        'assets' => assetDirectory(),
        'reviewItems' => 'review',
        'pageSections' => ['server'=>'view'],
    ];
}

function settingsSections(): array
{
    return ['workspace'=>'Workspace', 'appearance'=>'Appearance', 'datetime'=>'Date & time', 'editor'=>'Code editor', 'image'=>'Image editor', 'markdown'=>'Markdown',
        'json'=>'JSON viewer', 'source'=>'Source control', 'shortcuts'=>'Keyboard shortcuts'];
}

function routeUrl(string $route, array $params = []): string
{
    $config = routeConfig();
    if (!array_key_exists($route, $config['paths'])) throw new InvalidArgumentException('Unknown route.');
    unset($params['route']);
    if (!cleanRoutes()) {
        if ($route === 'manager') return $params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : './';
        if ($route === 'recover') { $route = 'login'; $params = ['recover'=>'1'] + $params; }
        return '?' . http_build_query(['route'=>$route] + $params, '', '&', PHP_QUERY_RFC3986);
    }
    $path = $config['paths'][$route];
    $key = $config['pageSections'][$route] ?? null;
    if ($key !== null && isset($params[$key]) && is_string($params[$key]) && preg_match('/^[a-z]{1,20}$/D', $params[$key])) {
        $path .= '/' . $params[$key];
        unset($params[$key]);
    }
    if ($route === 'manager' && isset($params['open'])) {
        $id = $params['open'];
        if ($id !== '/') $path = $config['workspaceItems'] . '/' . implode('/', array_map('rawurlencode', explode('/', $id)));
        unset($params['open']);
    }
    if ($route === 'manager' && isset($params['review']) && is_string($params['review'])) {
        $path = $config['reviewItems'] . '/' . implode('/', array_map('rawurlencode', explode('/', $params['review'])));
        unset($params['review']);
    }
    if ($route === 'image' && isset($params['image']) && validWorkspaceItem($params['image'])) {
        $path .= '/' . implode('/', array_map('rawurlencode', explode('/', $params['image'])));
        unset($params['image']);
    }
    if ($route === 'files' && isset($params['operation'])) {
        $operation = $params['operation'];
        if (!is_string($operation) || !preg_match('/^[a-z_]+$/D', $operation)) {
            throw new InvalidArgumentException('Invalid file operation.');
        }
        $id = $params['id'] ?? null;
        $segments = is_string($id) ? explode('/', $id) : [];
        if (isset($config['fileReads'][$operation]) && $id !== null && is_string($id)
            && !in_array('.', $segments, true) && !in_array('..', $segments, true)
            && !($operation === 'get_node' && ($id === '/' || $id === ''))) {
            $path .= '/' . $config['fileReads'][$operation];
            if (!($operation === 'get_node' && $id === '#')) {
                $path .= '/' . implode('/', array_map('rawurlencode', $segments));
            }
            unset($params['id']);
        } else {
            $path .= '/' . $operation;
        }
        unset($params['operation']);
    }
    $url = appBase() . $path;
    return $url . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}

function authUrl(string $page = 'login', ?string $back = null): string
{
    return routeUrl($page, $back === null ? [] : ['back'=>$back]);
}

function validWorkspaceItem(mixed $path): bool
{
    if (!is_string($path) || $path === '' || strlen($path) > 2048 || substr_count($path, '/') >= 32) return false;
    try {
        foreach (explode('/', $path) as $part) Workspace::checkName($part);
    } catch (RuntimeException) {
        return false;
    }
    return true;
}

/** Decode exactly once per segment. A decoded segment cannot contain a separator. */
function decodeWorkspaceItem(string $encoded): ?string
{
    if (preg_match('/%(?![0-9a-f]{2})/i', $encoded)) return null;
    $parts = array_map('rawurldecode', explode('/', $encoded));
    if (array_filter($parts, static fn($part) => str_contains($part, '/'))) return null;
    $path = implode('/', $parts);
    return validWorkspaceItem($path) ? $path : null;
}

/** Review paths accept both encoded and literal separators, decoded once. */
function decodeReviewItem(string $encoded): ?string
{
    if (preg_match('/%(?![0-9a-f]{2})/i', $encoded)) return null;
    $path = rawurldecode($encoded);
    return validWorkspaceItem($path) ? $path : null;
}

function pageSectionPath(string $path): ?array
{
    if (!preg_match('~^server/([a-z]{1,20})$~D', $path, $matches)) return null;
    return ['server', 'view', $matches[1]];
}

/** Rebuild navigation targets from approved page routes and parameters only. */
function pageReturnUrl(array $query): ?string
{
    $route = $query['route'] ?? 'manager';
    $settings = $query['settings'] ?? null;
    $drawer = is_string($settings) && isset(settingsSections()[$settings]) ? ['settings'=>$settings] : [];
    if ($route === 'manager' && isset($query['review'])) {
        if (!validWorkspaceItem($query['review'])) return null;
        $params = ['review'=>$query['review']];
        foreach (['checkpoint', 'from', 'to'] as $key) {
            if (isset($query[$key])) {
                if (!is_string($query[$key]) || !preg_match('/^[a-f0-9]{32,64}$/D', $query[$key])) return null;
                $params[$key] = $query[$key];
            }
        }
        if (isset($query['line'])) {
            if (!is_string($query['line']) || !preg_match('/^\d{1,7}$/D', $query['line'])) return null;
            $params['line'] = $query['line'];
        }
        if (isset($params['from']) !== isset($params['to']) || (isset($params['checkpoint']) && isset($params['from']))) return null;
        return (cleanRoutes() ? '' : './') . routeUrl('manager', $params + $drawer);
    }
    if ($route === 'database' || ($route === 'manager' && ($query['panel'] ?? '') === 'database')) {
        $params = [];
        foreach (['db', 'table', 'sort', 'entity'] as $key) {
            $value = $query[$key] ?? null;
            if (is_string($value) && strlen($value) <= 256 && preg_match('/^[^\x00-\x1f\x7f]+$/uD', $value)) $params[$key] = $value;
        }
        foreach (['connection'=>'/^(env-\d{1,2}|saved-[a-f0-9]{32})$/D', 'page'=>'/^[1-9]\d{0,3}$/D',
            'query'=>'/^[1-9]\d{0,5}$/D'] as $key => $pattern) {
            $value = $query[$key] ?? null;
            if (is_string($value) && preg_match($pattern, $value)) $params[$key] = $value;
        }
        $id = $query['id'] ?? null;
        if (isset($params['table']) && is_string($id) && strlen($id) <= 512 && preg_match('/^[^\x00-\x1f\x7f]*$/uD', $id)) {
            $params['id'] = $id;
        }
        foreach (['view'=>['columns', 'schema', 'query'], 'dir'=>['desc'],
            'action'=>['add-connection', 'edit-connection', 'insert', 'edit', 'duplicate', 'delete']] as $key => $choices) {
            $value = $query[$key] ?? null;
            if (in_array($value, $choices, true)) $params[$key] = $value;
        }
        return (cleanRoutes() ? '' : './') . routeUrl('database', $params + $drawer);
    }
    if ($route === 'manager' && !isset($query['open'])) {
        return $drawer ? (cleanRoutes() ? '' : './') . routeUrl('manager', $drawer) : './';
    }
    if ($route === 'server') {
        $section = $query['view'] ?? '';
        $params = is_string($section) && preg_match('/^[a-z]{1,20}$/D', $section) ? ['view'=>$section] : [];
        $search = $query['q'] ?? null;
        if (is_string($search) && strlen($search) <= 200) $params['q'] = $search;
        return (cleanRoutes() ? '' : './') . routeUrl($route, $params + $drawer);
    }
    if ($route !== 'image' && $route !== 'manager') return null;

    $key = $route === 'manager' ? 'open' : 'image';
    $path = $query[$key] ?? null;
    if (!validWorkspaceItem($path)) return null;
    return (cleanRoutes() ? '' : './') . routeUrl($route, [$key=>$path] + $drawer);
}

/**
 * Accept only the installation's own entry point or a directory-relative target.
 * The checked input is never written to Location directly.
 */
function validateAuthBack(mixed $back): ?string
{
    if (!is_string($back) || $back === '' || strlen($back) > 8192
        || strpbrk($back, "\\#") !== false || preg_match('/[\x00-\x20\x7f]/', $back)) return null;

    [$path, $query] = array_pad(explode('?', $back, 2), 2, '');
    $root = appBase();
    // The same installation path may use different percent-encoding case.
    if (str_starts_with($path, '/') && $root !== '/') {
        $segments = explode('/', substr($path, 1));
        $baseSegments = explode('/', trim($root, '/'));
        $matchesBase = count($segments) > count($baseSegments);
        foreach ($baseSegments as $index => $segment) {
            if (!isset($segments[$index]) || rawurldecode($segments[$index]) !== rawurldecode($segment)) {
                $matchesBase = false;
                break;
            }
        }
        if ($matchesBase) $path = $root . implode('/', array_slice($segments, count($baseSegments)));
    }
    $items = $root . routeConfig()['workspaceItems'] . '/';
    $reviews = $root . routeConfig()['reviewItems'] . '/';
    $images = $root . routeConfig()['paths']['image'] . '/';
    if (str_starts_with($path, $images)) {
        $item = decodeWorkspaceItem(substr($path, strlen($images)));
        if ($item === null || substr_count($query, '&') + substr_count($query, ';') > 8) return null;
        parse_str($query, $params);
        return pageReturnUrl(['route'=>'image', 'image'=>$item, 'settings'=>$params['settings'] ?? null]);
    }
    if (str_starts_with($path, $reviews)) {
        $item = decodeReviewItem(substr($path, strlen($reviews)));
        if ($item === null || substr_count($query, '&') + substr_count($query, ';') > 8) return null;
        parse_str($query, $params);
        $params['route'] = 'manager';
        $params['review'] = $item;
        return pageReturnUrl($params);
    }
    if (str_starts_with($path, $items)) {
        $item = decodeWorkspaceItem(substr($path, strlen($items)));
        if ($item === null || substr_count($query, '&') + substr_count($query, ';') > 8) return null;
        parse_str($query, $params);
        return pageReturnUrl(['route'=>'manager', 'open'=>$item, 'settings'=>$params['settings'] ?? null]);
    }
    $section = cleanRoutes() && str_starts_with($path, $root)
        ? pageSectionPath(substr($path, strlen($root))) : null;
    if ($section !== null) {
        [$route, $key, $value] = $section;
        $query .= '&route=' . $route . '&' . $key . '=' . $value;
    } elseif (in_array($path, [$root . 'image', $root . 'server', $root . 'database'], true)) {
        $query .= '&route=' . substr($path, strlen($root));
    } elseif ($path !== '' && $path !== './' && $path !== $root) return null;
    $separators = substr_count($query, '&') + substr_count($query, ';');
    if ($separators > 10) return null;
    parse_str($query, $params);
    if ($separators > 8 && ($params['route'] ?? null) !== 'database') return null;
    return pageReturnUrl($params);
}

/** Keep browser shortcuts separate across installations, workspaces and accounts. */
function browserShortcutScope(): string
{
    if (Database::open()) return '';
    return hash('sha256', FM_PUBLIC . "\0" . workspace()->path('/') . "\0" . fileMagicianCredentials()['email']);
}

function requireSignIn(): void
{
    try {
        $valid = fileMagicianSignedIn(fileMagicianCredentials());
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $valid = false;
    }
    if (!$valid) {
        unset($_SESSION['auth'], $_SESSION['csrf']);
        $back = $_SERVER['REQUEST_METHOD'] === 'GET' ? pageReturnUrl($_GET) : null;
        header('Location: ' . authUrl('login', $back));
        exit;
    }

    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function requireMethod(string ...$allowed): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'], $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        http_response_code(405);
        exit;
    }
}

function csrfToken(): string
{
    $version = FileMagician\Storage\State::workspaceVersion();
    return $version === '' ? $_SESSION['csrf'] : hash_hmac('sha256', $version, $_SESSION['csrf']);
}

function requireCsrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
        Database::log('denied', '', 403, '', 'Invalid request token');
        http_response_code(403);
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

function respond(callable $action): never
{
    header('Content-Type: application/json; charset=utf-8');
    try {
        echo json_encode($action(), JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        $status = $error instanceof RuntimeException && in_array($error->getCode(), [400, 403, 404, 409, 413, 415, 428, 429, 503, 507], true)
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
        http_response_code($status);
        echo json_encode(['error' => $status === 500 ? 'File operation failed.' : $error->getMessage()]);
    }
    exit;
}
