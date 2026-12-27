<?php
declare(strict_types=1);

/** Route configuration, URL generation and workspace path decoding. */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\WorkspacePaths;
use FileMagician\Core\Storage\StageLocation;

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

function assetUrl(string $path): string
{
    if (defined('FM_BUILD_ID')) {
        if (str_starts_with($path, 'assets/')) $path = substr($path, 7);
        elseif (str_ends_with($path, '.png')) $path = 'img/' . basename($path);
        $path = assetDirectory() . $path;
    }
    return appBase() . $path;
}

/** Module declarations contain class names, so only the selected controller is autoloaded. */
function moduleRoutes(): array
{
    static $registered;
    if ($registered !== null) return $registered;

    $routes = [];
    // New endpoints require a project and block POST on read-only projects by default.
    $register = static function (
        string $name, string $path, array $methods, string $controller,
        bool $requiresProject = true, bool $redirectToProjects = false, bool $writesProject = true,
    ) use (&$routes): void {
        if (isset($routes[$name]) || in_array($path, array_column($routes, 'path'), true)
            || in_array($name, ['recover', 'imageNew'], true) || in_array($path, ['forgot-password', 'image/new'], true)) {
            throw new LogicException("Duplicate route $name or path $path.");
        }
        $writesProject = $requiresProject && $writesProject && in_array('POST', $methods, true);
        $routes[$name] = compact('path', 'methods', 'controller', 'requiresProject', 'redirectToProjects', 'writesProject');
    };
    require __DIR__ . '/modules.php';
    return $registered = $routes;
}

/** Route paths and readable file operations are shared with the browser. */
function routeConfig(): array
{
    return [
        'paths' => array_map(static fn(array $route) => $route['path'], moduleRoutes())
            + ['recover'=>'forgot-password', 'imageNew'=>'image/new'],
        'project' => Projects::slug(),
        'projectId' => StageLocation::id() ?? Projects::id(),
        'stage' => StageLocation::id(),
        'stageRoutes' => StageLocation::id() ? StageLocation::ROUTES : [],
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
        'json'=>'JSON viewer', 'source'=>'Source control', 'shortcuts'=>'Keyboard shortcuts', 'backup'=>'Backup codes'];
}

function routeUrl(string $route, array $params = []): string
{
    return buildRouteUrl($route, $params, routeConfig(), appBase(), cleanRoutes());
}

/** Build a URL from explicit configuration so routing can be tested independently of a request. */
function buildRouteUrl(string $route, array $params, array $config, string $base, bool $clean): string
{
    if (!array_key_exists($route, $config['paths'])) throw new InvalidArgumentException('Unknown route.');
    unset($params['route']);
    if ($config['project'] !== null && !in_array($route, ['login', 'recover', 'projects'], true)) {
        $params += ['project'=>$config['project']];
    }
    if (isset($config['stage']) && in_array($route, $config['stageRoutes'], true)
        && ($params['project'] ?? null) === $config['project']) {
        $params += ['stage'=>$config['stage']];
    }
    if (!$clean) {
        if ($route === 'manager') return $base . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
        if ($route === 'recover') { $route = 'login'; $params = ['recover'=>'1'] + $params; }
        return $base . '?' . http_build_query(['route'=>$route] + $params, '', '&', PHP_QUERY_RFC3986);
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
    if ($route === 'image' && validWorkspaceItem($params['image'] ?? null)
        && $path . '/' . $params['image'] !== $config['paths']['imageNew']) {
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
    $url = $base . $path;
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
        foreach (explode('/', $path) as $part) WorkspacePaths::checkName($part);
    } catch (RuntimeException) {
        return false;
    }
    return true;
}

/** Decode exactly once per segment. A decoded segment cannot contain a separator. */
function decodeItem(string $encoded): ?string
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

