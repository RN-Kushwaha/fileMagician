<?php
declare(strict_types=1);

/** Validate and rebuild same-installation destinations for sign-in redirects. */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

use FileMagician\Core\Configuration\Projects;

/** Rebuild navigation targets from approved page routes and parameters only. */
function pageReturnUrl(array $query): ?string
{
    $route = $query['route'] ?? 'manager';
    $settings = $query['settings'] ?? null;
    $drawer = is_string($settings) && isset(settingsSections()[$settings]) ? ['settings'=>$settings] : [];
    if (isset($query['project'])) {
        if (!Projects::validReference($query['project'])) return null;
        $drawer['project'] = $query['project'];
    }
    if (isset($query['stage'])) {
        if (!is_string($query['stage']) || !preg_match('/^[a-f0-9]{32}$/D', $query['stage'])) return null;
        $drawer['stage'] = $query['stage'];
    }
    if ($route === 'assistant' && isset($drawer['stage'])) return routeUrl('assistant', $drawer);
    if ($route === 'releases') {
        $workspace = $query['workspace'] ?? null;
        if (is_string($workspace) && preg_match('/^[a-f0-9]{32}$/D', $workspace)) $drawer['workspace'] = $workspace;
        return routeUrl('releases', $drawer);
    }
    if ($route === 'projects') {
        $params = [];
        foreach (['from', 'edit'] as $key) {
            if (Projects::validReference($query[$key] ?? null)) $params[$key] = $query[$key];
        }
        if (($query['view'] ?? null) === 'new' && !isset($params['edit'])) $params['view'] = 'new';
        return routeUrl('projects', $params + $drawer);
    }
    if ($route === 'mail') {
        $folder = $query['folder'] ?? null;
        $params = validWorkspaceItem($folder) ? ['folder'=>$folder] : [];
        $view = $query['view'] ?? null;
        if ($view === 'defaults') $view = 'settings';
        if (is_string($view) && isset(\FileMagician\Modules\Mail\Controllers\WorkspaceController::VIEWS[$view])) {
            $params['view'] = $view;
        }
        $template = $query['template'] ?? null;
        if ($view === 'templates' && is_string($template) && (validRouteId($template) || preg_match('/^(?:new|starter-[a-z0-9-]{1,80})$/D', $template))) {
            $params['template'] = $template;
            foreach (['panel'=>['settings','testing'], 'mode'=>['source','design','blocks'], 'preview'=>['mobile','text','rendered']] as $key=>$allowed) {
                if (in_array($query[$key] ?? null, $allowed, true)) $params[$key] = $query[$key];
            }
        }
        $submission = $query['submission'] ?? null;
        if (is_string($submission) && preg_match('/^\d{10}-[a-f0-9]{24}$/D', $submission)) $params['submission'] = $submission;
        return routeUrl('mail', $params + $drawer);
    }
    if ($route === 'builder') {
        if (($query['scope'] ?? null) === 'account' || !isset($drawer['project'])) $drawer['scope'] = 'account';
        if (validRouteId($query['site'] ?? null)) $drawer['site'] = $query['site'];
        if (is_string($query['page'] ?? null) && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $query['page'])) {
            $drawer['page'] = $query['page'];
        }
        return routeUrl('builder', $drawer);
    }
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
        return routeUrl('manager', $params + $drawer);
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
        return routeUrl('database', $params + $drawer);
    }
    if ($route === 'manager' && !isset($query['open'])) {
        if (in_array($query['panel'] ?? null, ['source', 'bookmarks', 'terminal'], true)) $drawer['panel'] = $query['panel'];
        return $drawer ? routeUrl('manager', $drawer) : './';
    }
    if ($route === 'server') {
        $section = $query['view'] ?? '';
        $params = is_string($section) && preg_match('/^[a-z]{1,20}$/D', $section) ? ['view'=>$section] : [];
        $search = $query['q'] ?? null;
        if (is_string($search) && strlen($search) <= 200) $params['q'] = $search;
        return routeUrl($route, $params + $drawer);
    }
    if ($route === 'imageNew' || ($route === 'image' && !isset($query['image']))) return routeUrl('imageNew', $drawer);
    if ($route !== 'image' && $route !== 'manager') return null;
    $key = $route === 'manager' ? 'open' : 'image';
    $path = $query[$key] ?? null;
    if (!validWorkspaceItem($path)) return null;
    return routeUrl($route, [$key=>$path] + $drawer);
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
    $page = [];
    if (!in_array($path, ['', './', $root], true)) {
        if (!str_starts_with($path, $root)) return null;
        $page = pagePath(substr($path, strlen($root)), routeConfig());
        if ($page === null) return null;
    }
    $separators = substr_count($query, '&') + substr_count($query, ';');
    if ($separators > 10) return null;
    parse_str($query, $params);
    $params = $page + $params;
    if ($separators > 8 && ($params['route'] ?? null) !== 'database') return null;
    return pageReturnUrl($params);
}
