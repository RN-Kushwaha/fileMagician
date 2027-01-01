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
    static $base, $script;
    if (isset($base) && $script === ($_SERVER['SCRIPT_NAME'] ?? null)) return $base;
    $script = $_SERVER['SCRIPT_NAME'] ?? null;
    $directory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    return $base = rtrim(implode('/', array_map('rawurlencode', explode('/', $directory))), '/') . '/';
}

// Production links literal asset references directly to their final paths.
if (!\defined('FM_PACKAGED')) {
    function assetUrl(string $path): string
    {
        return appBase() . $path;
    }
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
    static $paths;
    $paths ??= array_map(static fn(array $route) => $route['path'], moduleRoutes())
        + ['recover'=>'forgot-password', 'imageNew'=>'image/new'];
    // Each optional path component has a parameter, a literal prefix and a value pattern.
    // PHP and the browser consume them in order, leaving filters in the query string.
    $id = '[a-f0-9]{32}';
    $name = '[^/\\\\\x00-\x1f\x7f]{1,256}';
    return [
        'settingsSections' => array_keys(settingsSections()),
        'scopedPages' => ['manager','image','imageNew','server','assistant','builder','database','mail'],
        'pageSegments' => [
            'builder' => [['scope','','account'], ['site','sites',$id], ['page','pages','[a-z0-9][a-z0-9-]{0,63}']],
            'database' => [
                ['db','db',$name], ['table','tables',$name], ['view','','columns|schema|query'],
                ['entity','entity',$name], ['query','tabs','[1-9][0-9]{0,5}'],
                ['id','rows','[a-zA-Z0-9_-]{1,256}'], ['action','','add-connection|edit-connection|insert|edit|duplicate|delete'],
            ],
            'mail/templates' => [['template','edit',$id], ['template','','new|starter-[a-z0-9-]{1,80}']],
            'mail/history' => [['submission','','[0-9]{10}-[a-f0-9]{24}']],
        ],
        'paths' => $paths,
        'project' => Projects::slug(),
        'projectId' => StageLocation::id() ?? Projects::id(),
        'stage' => StageLocation::id(),
        'stageRoutes' => StageLocation::id() ? StageLocation::ROUTES : [],
        'fileReads' => ['get_node'=>'node', 'get_content'=>'content'],
        'workspaceItems' => 'files',
        'reviewItems' => 'review',
        'pageSections' => ['server'=>'view', 'mail'=>'view', 'projects'=>'view'],
    ];
}

function settingsSections(): array
{
    return ['workspace'=>'Workspace', 'storage'=>'Storage', 'backups'=>'Database backups', 'appearance'=>'Appearance', 'datetime'=>'Date & time', 'editor'=>'Code editor', 'image'=>'Image editor', 'markdown'=>'Markdown',
        'json'=>'JSON viewer', 'source'=>'Source control', 'shortcuts'=>'Keyboard shortcuts', 'updates'=>'Updates', 'backup'=>'Backup codes'];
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
    if ($route === 'releases' && Projects::validReference($params['project'] ?? null)) {
        $path .= '/' . $params['project'];
        unset($params['project']);
    }
    if ($route === 'projects' && Projects::validReference($params['edit'] ?? null)) {
        $path .= '/edit/' . $params['edit'];
        unset($params['edit'], $params['view']);
    }
    if ($route === 'releases' && validRouteId($params['workspace'] ?? null)) {
        $path .= '/workspace/' . $params['workspace'];
        unset($params['workspace']);
    }
    if ($route === 'mail' && !isset($params['view']) && isset($params['submission'])) $params['view'] = 'history';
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
    if ($route === 'manager' && $path === '') {
        if (in_array($params['panel'] ?? null, ['source','bookmarks','terminal'], true)) {
            $path = $params['panel'];
            unset($params['panel']);
        } elseif (is_string($params['settings'] ?? null) && isset(settingsSections()[$params['settings']])) {
            $path = 'settings/' . $params['settings'];
            unset($params['settings']);
        }
    }
    foreach ($config['pageSegments'][$path] ?? [] as [$key, $prefix, $pattern]) {
        $value = $params[$key] ?? null;
        if (is_int($value)) $value = (string)$value;
        if (!validPageSegment($value, $pattern)) continue;
        $path .= '/' . ($prefix === '' ? '' : $prefix . '/') . rawurlencode($value);
        unset($params[$key]);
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
    if (in_array($route, $config['scopedPages'], true)) {
        $scope = [];
        if (Projects::validReference($params['project'] ?? null)) {
            $scope[] = 'project/' . $params['project'];
            unset($params['project']);
        }
        if (validRouteId($params['stage'] ?? null)) {
            $scope[] = 'stage/' . $params['stage'];
            unset($params['stage']);
        }
        if ($path !== '') $scope[] = $path;
        $path = implode('/', $scope);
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

function validRouteId(mixed $id): bool
{
    return is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id);
}

function validPageSegment(mixed $value, string $pattern): bool
{
    return is_string($value) && $value !== '.' && $value !== '..' && strlen($value) <= 256
        && preg_match('~^(?:' . $pattern . ')$~uD', $value);
}

/** Upgrade bookmarked query URLs without redirecting API calls or rewriting review separators. */
function pageRedirect(string $route, string $path, array $query): ?string
{
    $config = routeConfig();
    if (!in_array($route, [...$config['scopedPages'], 'projects', 'releases'], true)) return null;
    if ($route === 'manager') {
        if (isset($query['open']) && !validWorkspaceItem($query['open'])) return null;
        if (isset($query['review']) && ($path !== '' || !validWorkspaceItem($query['review']))) return null;
    }
    if (($query['route'] ?? null) === 'imageNew') $route = 'imageNew';
    $url = buildRouteUrl($route, $query, $config, appBase(), true);
    return parse_url($url, PHP_URL_PATH) === appBase() . $path ? null : $url;
}

/** Decode a browser page for both dispatch and sign-in. API routes never acquire page prefixes. */
function pagePath(string $path, array $config): ?array
{
    $scope = [];
    if (preg_match('~^project/([^/]+)(?:/|$)~D', $path, $match)) {
        if (!Projects::validReference($match[1])) return null;
        $scope['project'] = $match[1];
        $path = substr($path, strlen($match[0]));
    }
    if (preg_match('~^stage/([a-f0-9]{32})(?:/|$)~D', $path, $match)) {
        $scope['stage'] = $match[1];
        $path = substr($path, strlen($match[0]));
    }
    $page = pageDestination($path, $config);
    if (!$page || ($scope && !in_array($page['route'], $config['scopedPages'], true))) return null;
    return $scope + $page;
}

function pageDestination(string $path, array $config): ?array
{
    if ($path === 'releases') return ['route'=>'releases'];
    foreach ([...$config['scopedPages'], 'projects', 'releases'] as $route) {
        if ($path === $config['paths'][$route]) return ['route'=>$route];
    }
    foreach ([$config['workspaceItems']=>'open', $config['reviewItems']=>'review', $config['paths']['image']=>'image'] as $prefix=>$key) {
        if (!str_starts_with($path, $prefix . '/')) continue;
        $encoded = substr($path, strlen($prefix) + 1);
        $item = $key === 'review' ? decodeReviewItem($encoded) : decodeItem($encoded);
        return $item === null ? null : ['route'=>$key === 'image' ? 'image' : 'manager', $key=>$item];
    }
    if (in_array($path, ['source','bookmarks','terminal'], true)) return ['route'=>'manager', 'panel'=>$path];
    if (str_starts_with($path, 'settings/') && isset(settingsSections()[substr($path, 9)])) {
        return ['route'=>'manager', 'settings'=>substr($path, 9)];
    }
    if (preg_match('~^projects/releases(?:/([^/]+))?/workspace/([a-f0-9]{32})$~D', $path, $matches)) {
        if ($matches[1] !== '' && !Projects::validReference($matches[1])) return null;
        return ['route'=>'releases', 'workspace'=>$matches[2]] + ($matches[1] === '' ? [] : ['project'=>$matches[1]]);
    }
    if (preg_match('~^projects/(edit|releases)/([^/]+)$~D', $path, $matches)) {
        if (!Projects::validReference($matches[2])) return null;
        return $matches[1] === 'edit' ? ['route'=>'projects', 'edit'=>$matches[2]] : ['route'=>'releases', 'project'=>$matches[2]];
    }
    foreach ($config['pageSegments'] as $base=>$rules) {
        if (!str_starts_with($path, $base . '/')) continue;
        $parts = explode('/', substr($path, strlen($base) + 1));
        $params = str_starts_with($base, 'mail/') ? ['route'=>'mail', 'view'=>substr($base, 5)] : ['route'=>$base];
        $i = 0;
        foreach ($rules as [$key, $prefix, $pattern]) {
            if (isset($params[$key]) || ($prefix !== '' && ($parts[$i] ?? null) !== $prefix)) continue;
            $offset = $i + ($prefix === '' ? 0 : 1);
            $raw = $parts[$offset] ?? '';
            if (preg_match('/%(?![0-9a-f]{2})/i', $raw)) return null;
            $value = rawurldecode($raw);
            if (!validPageSegment($value, $pattern)) continue;
            $params[$key] = $value;
            $i = $offset + 1;
        }
        return $i === count($parts) ? $params : null;
    }
    if (!preg_match('~^(server|mail|projects)/([a-z]{1,20})$~D', $path, $matches)) return null;
    return ['route'=>$matches[1], 'view'=>$matches[2]];
}
