/** Build application URLs from the route configuration supplied by PHP. */
const config = JSON.parse(document.body.dataset.routeConfig);
const clean = document.body.dataset.cleanRoutes === '1';
const base = document.body.dataset.routeBase;
const encodeQuery = params => params.toString().replace(/\+/g, '%20').replace(/\*/g, '%2A');
const encodeSegment = value => encodeURIComponent(value).replace(/[!'()*]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase());
let encodedReviewSlashes = true;
let reviewProbe;

const reference = value => !!value && value.length <= 64 && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(value);
const routeId = value => /^[a-f0-9]{32}$/.test(value ?? '');
const validSegment = (value, pattern) => value && value !== '.' && value !== '..'
    && new TextEncoder().encode(value).length <= 256 && new RegExp('^(?:' + pattern + ')$','u').test(value);

function pagePath(pathname = location.pathname) {
    const baseSegments = base.split('/').filter(Boolean);
    const segments = pathname.split('/').slice(1);
    if (!baseSegments.every((part,index) => decodeURIComponent(part) === decodeURIComponent(segments[index] || ''))) return null;
    const parts = segments.slice(baseSegments.length);
    if (parts[0] === 'project' && reference(parts[1])) parts.splice(0,2);
    if (parts[0] === 'stage' && routeId(parts[1])) parts.splice(0,2);
    return parts.join('/');
}

function routeSegments(route) {
    const path = pagePath();
    return path?.startsWith(route + '/') ? path.slice(route.length + 1).split('/') : null;
}

/** Read page state on initial load and on Back/Forward, with path values taking priority. */
export function pageParams(route) {
    const params = new URLSearchParams(location.search);
    // The server already resolved the project from the path. Keep it when changing pages.
    if (clean && config.project) params.delete('project');
    const parts = routeSegments(route);
    if (!parts) return params;
    let i = 0;
    for (const [key,prefix,pattern] of config.pageSegments[route]) {
        if (prefix && parts[i] !== prefix) continue;
        const offset = i + (prefix ? 1 : 0);
        const value = decodeURIComponent(parts[offset] ?? '');
        if (!validSegment(value,pattern)) continue;
        params.set(key,value);
        i = offset + 1;
    }
    return params;
}

export function workspacePanelFromUrl() {
    const path = pagePath();
    return ['source','bookmarks','terminal'].includes(path) ? path : new URLSearchParams(location.search).get('panel');
}

/** A panel may own the workspace root, but must never replace an open file or diff. */
export function replaceWorkspacePanel(panel) {
    if (!clean || workspaceItemFromUrl() || reviewItemFromUrl()) return;
    const url = withSettingsState(routeUrl('manager', panel ? {panel} : {}));
    if (url.href !== location.href) history.replaceState(history.state,'',url);
}

export function releaseWorkspaceFromUrl() {
    return pagePath()?.match(/\/workspace\/([a-f0-9]{32})$/)?.[1] ?? new URLSearchParams(location.search).get('workspace');
}

function workspacePathFromUrl(route, parameter) {
    try {
        const segments = routeSegments(route);
        if (segments === null) return new URLSearchParams(location.search).get(parameter);
        const parts = segments.map(decodeURIComponent);
        return parts.every(part => part && part !== '.' && part !== '..' && !part.includes('/') && !part.includes('\\')) ? parts.join('/') : null;
    } catch { return null; }
}

function validWorkspaceItem(path) {
    const parts = path.split('/');
    const bytes = new TextEncoder();
    return path !== '' && bytes.encode(path).length <= 2048 && parts.length <= 32 && parts.every(part =>
        bytes.encode(part).length <= 255 && !['', '.', '..', '.git', '.gitkeep'].includes(part.toLowerCase())
        && !/[\\\p{Cc}\uD800-\uDFFF]/u.test(part));
}

export function reviewItemFromUrl() {
    try {
        const segments = routeSegments(config.reviewItems);
        if (segments !== null) return decodeURIComponent(segments.join('/'));
        return new URLSearchParams(location.search).get('review');
    }
    catch { return null; }
}

/** Apache may reject encoded slashes before rewriting; use literal separators there. */
export function ensureReviewPath() {
    if (!clean) return Promise.resolve();
    return reviewProbe ??= fetch(routeUrl('manager', {review:'filemagician-probe/path'}), {cache:'no-store'})
        .then(response => { encodedReviewSlashes = response.ok && !response.redirected && response.headers.get('X-FM-Review') === '1'; })
        .catch(() => { encodedReviewSlashes = false; });
}

export function workspaceItemFromUrl() {
    return workspacePathFromUrl(config.workspaceItems, 'open');
}

export function imageItemFromUrl() {
    if (pagePath() === config.paths.imageNew || new URLSearchParams(location.search).get('route') === 'imageNew') return null;
    return workspacePathFromUrl(config.paths.image, 'image');
}

export function settingsSectionFromUrl() {
    return routeSegments('settings')?.[0] ?? new URLSearchParams(location.search).get('settings');
}

export function mailTemplateFromUrl() {
    return pageParams('mail/templates').get('template');
}

/** Keep drawer state on the current page without changing its file or section. */
export function withSettingsState(url, section = settingsSectionFromUrl()) {
    const target = new URL(url, location.href);
    const path = pagePath(target.pathname);
    if (clean && target.origin === location.origin && (path === '' || path?.startsWith('settings/'))) {
        const params = target.searchParams;
        params.delete('settings');
        if (section !== null) params.set('settings',section);
        return new URL(routeUrl('manager',params),target);
    }
    if (target.searchParams.get('settings') === section) return target;
    if (section === null) target.searchParams.delete('settings');
    else target.searchParams.set('settings', section);
    target.search = encodeQuery(target.searchParams);
    return target;
}

export const projectId = config.projectId ?? config.project;

export function routeUrl(route, values = {}) {
    if (!Object.hasOwn(config.paths, route)) throw new Error('Unknown route: ' + route);
    const params = new URLSearchParams(values);
    params.delete('route');
    if (config.project && !params.has('project') && !['login', 'recover', 'projects'].includes(route)) params.set('project', config.project);
    if (config.stage && config.stageRoutes.includes(route) && params.get('project') === config.project) params.set('stage', config.stage);
    if (!clean) {
        if (route === 'manager') return base + (params.size ? '?' + encodeQuery(params) : '');
        if (route === 'recover') { route = 'login'; params.set('recover', '1'); }
        const query = new URLSearchParams({route});
        for (const [key, value] of params) query.append(key, value);
        return base + '?' + encodeQuery(query);
    }
    let path = config.paths[route];
    if (route === 'projects' || route === 'releases') {
        const parameter = route === 'projects' ? 'edit' : 'project';
        const slug = params.get(parameter);
        if (reference(slug)) {
            path += (route === 'projects' ? '/edit/' : '/') + slug;
            params.delete(parameter);
            if (route === 'projects') params.delete('view');
        }
    }
    if (route === 'releases' && routeId(params.get('workspace'))) {
        path += '/workspace/' + params.get('workspace');
        params.delete('workspace');
    }
    if (route === 'mail' && !params.has('view') && params.has('submission')) params.set('view','history');
    const key = config.pageSections[route];
    if (key && /^[a-z]{1,20}$/.test(params.get(key) ?? '')) {
        path += '/' + params.get(key);
        params.delete(key);
    }
    if (route === 'manager' && params.has('open')) {
        const id = params.get('open');
        if (id !== '/') path = config.workspaceItems + '/' + id.split('/').map(encodeSegment).join('/');
        params.delete('open');
    }
    if (route === 'manager' && params.has('review')) {
        const id = params.get('review');
        path = config.reviewItems + '/' + (encodedReviewSlashes ? encodeSegment(id) : id.split('/').map(encodeSegment).join('/'));
        params.delete('review');
    }
    if (route === 'manager' && !path) {
        if (['source','bookmarks','terminal'].includes(params.get('panel'))) {
            path = params.get('panel');
            params.delete('panel');
        } else if (config.settingsSections.includes(params.get('settings'))) {
            path = 'settings/' + params.get('settings');
            params.delete('settings');
        }
    }
    for (const [key,prefix,pattern] of config.pageSegments[path] ?? []) {
        const value = params.get(key);
        if (!validSegment(value,pattern)) continue;
        path += '/' + (prefix ? prefix + '/' : '') + encodeSegment(value);
        params.delete(key);
    }
    if (route === 'image' && params.has('image')) {
        const id = params.get('image');
        if (path + '/' + id !== config.paths.imageNew && validWorkspaceItem(id)) {
            path += '/' + id.split('/').map(encodeSegment).join('/');
            params.delete('image');
        }
    }
    if (route === 'files' && params.has('operation')) {
        const operation = params.get('operation');
        if (!/^[a-z_]+$/.test(operation)) throw new Error('Invalid file operation.');
        const id = params.get('id');
        const segments = id?.split('/');
        if (Object.hasOwn(config.fileReads, operation) && id !== null && segments.every(part => part !== '.' && part !== '..')
            && !(operation === 'get_node' && (id === '/' || id === ''))) {
            path += '/' + config.fileReads[operation];
            if (!(operation === 'get_node' && id === '#')) path += '/' + segments.map(encodeSegment).join('/');
            params.delete('id');
        } else path += '/' + operation;
        params.delete('operation');
    }
    if (config.scopedPages.includes(route)) {
        const scope = [];
        if (reference(params.get('project'))) {
            scope.push('project/' + params.get('project'));
            params.delete('project');
        }
        if (routeId(params.get('stage'))) {
            scope.push('stage/' + params.get('stage'));
            params.delete('stage');
        }
        if (path) scope.push(path);
        path = scope.join('/');
    }
    const query = encodeQuery(params);
    return base + path + (query ? '?' + query : '');
}
