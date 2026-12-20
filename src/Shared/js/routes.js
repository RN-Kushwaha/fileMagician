/** Build application URLs from the route configuration supplied by PHP. */
const config = JSON.parse(document.body.dataset.routeConfig);
const clean = document.body.dataset.cleanRoutes === '1';
const base = document.body.dataset.routeBase;
const encodeQuery = params => params.toString().replace(/\+/g, '%20').replace(/\*/g, '%2A');
const encodeSegment = value => encodeURIComponent(value).replace(/[!'()*]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase());
let encodedReviewSlashes = true;
let reviewProbe;

export function reviewItemFromUrl() {
    try {
        const baseSegments = base.split('/').filter(Boolean);
        const pathSegments = location.pathname.split('/').slice(1);
        const matchesBase = baseSegments.every((part, index) => decodeURIComponent(part) === decodeURIComponent(pathSegments[index] || ''));
        if (matchesBase && pathSegments[baseSegments.length] === config.reviewItems && pathSegments.length > baseSegments.length + 1) {
            return decodeURIComponent(pathSegments.slice(baseSegments.length + 1).join('/'));
        }
        return new URLSearchParams(location.search).get('review');
    }
    catch { return null; }
}

/** Apache may reject encoded slashes before rewriting; use literal separators there. */
export function ensureReviewPath() {
    if (!clean) return Promise.resolve();
    return reviewProbe ??= fetch(routeUrl('manager', {review:'filemagician-probe/path'}), {cache:'no-store'})
        .then(response => { encodedReviewSlashes = response.ok && !response.redirected && response.headers.get('X-FileMagician-Review') === '1'; })
        .catch(() => { encodedReviewSlashes = false; });
}

export function workspaceItemFromUrl() {
    const prefix = base + config.workspaceItems + '/';
    if (location.pathname.startsWith(prefix)) {
        return location.pathname.slice(prefix.length).split('/').map(decodeURIComponent).join('/');
    }
    return new URLSearchParams(location.search).get('open');
}

export function imageItemFromUrl() {
    try {
        const baseSegments = base.split('/').filter(Boolean);
        const segments = location.pathname.split('/').slice(1);
        const matchesBase = baseSegments.every((part, index) => decodeURIComponent(part) === decodeURIComponent(segments[index] || ''));
        if (matchesBase && segments[baseSegments.length] === config.paths.image && segments.length > baseSegments.length + 1) {
            const parts = segments.slice(baseSegments.length + 1).map(decodeURIComponent);
            return parts.every(part => part && part !== '.' && part !== '..' && !part.includes('/') && !part.includes('\\')) ? parts.join('/') : null;
        }
        return new URLSearchParams(location.search).get('image');
    } catch { return null; }
}

export function settingsSectionFromUrl() {
    return new URLSearchParams(location.search).get('settings');
}

/** Keep drawer state on the current page without changing its file or section. */
export function withSettingsState(url, section = settingsSectionFromUrl()) {
    const target = new URL(url, location.href);
    if (target.searchParams.get('settings') === section) return target;
    if (section === null) target.searchParams.delete('settings');
    else target.searchParams.set('settings', section);
    target.search = encodeQuery(target.searchParams);
    return target;
}

export const assetUrl = path => base + config.assets + path;

export function routeUrl(route, values = {}) {
    if (!Object.hasOwn(config.paths, route)) throw new Error('Unknown route: ' + route);
    const params = new URLSearchParams(values);
    params.delete('route');
    if (!clean) {
        if (route === 'manager') return params.size ? '?' + encodeQuery(params) : './';
        if (route === 'recover') { route = 'login'; params.set('recover', '1'); }
        const query = new URLSearchParams({route});
        for (const [key, value] of params) query.append(key, value);
        return '?' + encodeQuery(query);
    }
    let path = config.paths[route];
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
    if (route === 'image' && params.has('image')) {
        const id = params.get('image');
        const parts = id.split('/');
        if (id && parts.every(part => part && part !== '.' && part !== '..' && !part.includes('\\'))) {
            path += '/' + parts.map(encodeSegment).join('/');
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
    const query = encodeQuery(params);
    return base + path + (query ? '?' + query : '');
}
