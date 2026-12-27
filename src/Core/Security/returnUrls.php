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
    if ($route === 'releases') return routeUrl('releases', $drawer);
    if ($route === 'projects') {
        $params = [];
        foreach (['from', 'edit'] as $key) {
            if (Projects::validReference($query[$key] ?? null)) $params[$key] = $query[$key];
        }
        return routeUrl('projects', $params + $drawer);
    }
    if ($route === 'mail') {
        $folder = $query['folder'] ?? null;
        $params = validWorkspaceItem($folder) ? ['folder'=>$folder] : [];
        $submission = $query['submission'] ?? null;
        if (is_string($submission) && preg_match('/^\d{10}-[a-f0-9]{24}$/D', $submission)) $params['submission'] = $submission;
        return routeUrl('mail', $params + $drawer);
    }
    if ($route === 'builder') {
        if (($query['scope'] ?? null) === 'account' || !isset($drawer['project'])) $drawer['scope'] = 'account';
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
    $config = routeConfig();
    $items = $root . $config['workspaceItems'] . '/';
    $reviews = $root . $config['reviewItems'] . '/';
    $images = $root . $config['paths']['image'] . '/';
    $newImage = $root . $config['paths']['imageNew'];
    if ($path !== $newImage && str_starts_with($path, $images)) {
        $item = decodeItem(substr($path, strlen($images)));
        if ($item === null || substr_count($query, '&') + substr_count($query, ';') > 8) return null;
        parse_str($query, $params);
        return pageReturnUrl(['route'=>'image', 'image'=>$item, 'settings'=>$params['settings'] ?? null, 'project'=>$params['project'] ?? null, 'stage'=>$params['stage'] ?? null]);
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
        $item = decodeItem(substr($path, strlen($items)));
        if ($item === null || substr_count($query, '&') + substr_count($query, ';') > 8) return null;
        parse_str($query, $params);
        return pageReturnUrl(['route'=>'manager', 'open'=>$item, 'settings'=>$params['settings'] ?? null, 'project'=>$params['project'] ?? null, 'stage'=>$params['stage'] ?? null]);
    }
    $section = str_starts_with($path, $root)
        ? pageSectionPath(substr($path, strlen($root))) : null;
    if ($section !== null) {
        [$route, $key, $value] = $section;
        $query .= '&route=' . $route . '&' . $key . '=' . $value;
    } elseif ($path === $newImage) {
        $query .= '&route=imageNew';
    } elseif (in_array($path, [$root . 'image', $root . 'server', $root . 'database', $root . 'projects', $root . 'builder', $root . 'mail', $root . 'releases', $root . 'assistant'], true)) {
        $query .= '&route=' . substr($path, strlen($root));
    } elseif ($path !== '' && $path !== './' && $path !== $root) return null;
    $separators = substr_count($query, '&') + substr_count($query, ';');
    if ($separators > 10) return null;
    parse_str($query, $params);
    if ($separators > 8 && ($params['route'] ?? null) !== 'database') return null;
    return pageReturnUrl($params);
}

