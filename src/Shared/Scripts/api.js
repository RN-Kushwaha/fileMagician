import { routeUrl } from './routes.js';
/**
 * Send same-origin requests, attach the CSRF token to writes and report errors. Notify
 * open editors when a file or parent folder moves or disappears.
 */
import { formatDateTime } from './datetime.js';
import { createElement, KeyRound } from 'lucide';
import { shortcutKey, changeShortcut, moveShortcuts } from '../../Modules/Activity/Scripts/shortcuts.js';
import { checkSession, sessionFetch } from './session.js';

export { csrf } from './session.js';
export const byId = id => document.getElementById(id);
export { notify, fail } from './toast.js';

export async function request(url, data, options = {}) {
    const response = await sessionFetch(url, data == null ? options : {
        ...options, method: 'POST', body: data instanceof FormData ? data : new URLSearchParams(data)
    });
    if (response.redirected || response.status === 403) void checkSession();
    if (response.redirected) throw new Error('Session expired. Sign in again to resume.');
    let result;
    try { result = await response.json(); }
    catch {
        options.signal?.throwIfAborted();
        throw new Error(response.ok ? 'The server returned an invalid response. Try refreshing.' :
            'The request failed (HTTP ' + response.status + '). Check the server configuration and try again.');
    }
    if (result === null || typeof result !== 'object') throw new Error('The server returned an invalid response. Try refreshing.');
    if (!response.ok || result.error) {
        throw Object.assign(new Error(result.error || 'Operation failed.'), {status:response.status});
    }
    if (shortcutKey && result.info?.path && url === routeUrl('files', {operation:'get_content', id:result.info.path})) {
        changeShortcut('open', result.info.path);
    }
    return result;
}

export const fileEvents = new EventTarget();
if (shortcutKey) fileEvents.addEventListener('pathchange', event => moveShortcuts(event.detail));

export async function mutate(operation, data) {
    if (operation === 'compress' || operation === 'extract') {
        const { startJob } = await import('./workspaceJobs.js');
        return (await startJob(operation, data)).result;
    }
    const result = await request(routeUrl('files', {operation}), data);
    if (['rename_node', 'move_node', 'delete_node'].includes(operation)) {
        fileEvents.dispatchEvent(new CustomEvent('pathchange', {
            detail: {from: data.id, to: result.id}
        }));
    }
    return result;
}

export function placeRefreshButton(inFolder = !byId('uploader').hidden) {
    const refresh = byId('refreshHandler');
    const newFile = byId('newFile');
    if (inFolder && newFile && !matchMedia('(max-width: 760px)').matches) {
        newFile.after(refresh);
    } else {
        byId('settingsHandler').before(refresh);
    }
}

export function show(panel, details = '') {
    placeRefreshButton(panel === 'uploader');
    for (const child of byId('right_panel').children) child.hidden = child.id !== panel;
    const preview = byId('previewToolbar');
    preview.querySelector(':popover-open')?.hidePopover();
    preview.hidden = panel !== 'imageEditor' && panel !== 'docViewer';
    preview.toggleAttribute('data-image', panel === 'imageEditor');
    byId('folderToolbar').hidden = false;
    byId('folderToolbar').toggleAttribute('data-folder-active', panel === 'uploader');
    if (panel !== 'uploader') byId('folderToolbar').querySelector(':popover-open')?.hidePopover();
    byId('folderContext').hidePopover();
    setStatusDetails(details);
    byId('line').textContent = '';
    byId('line').removeAttribute('title');
    byId('line').classList.remove('editorStatus');
    if (panel !== 'docViewer') byId('docViewer').replaceChildren();
}

export function numericPermission(info) {
    const mode = String(info?.permission ?? '');
    return /^[0-7]{4}$/.test(mode) && mode[0] === '0' ? mode.slice(1) : mode || '—';
}

export const statusSeparator = '\u2003';

/** Keep each status item independently understandable, including when truncated. */
export function setStatusDetails(text) {
    const details = byId('details');
    const content = document.createDocumentFragment();
    const items = String(text).split(statusSeparator);
    items.forEach((item, index) => {
        if (index) content.append(document.createTextNode(statusSeparator));
        const field = document.createElement('span');
        const permission = /^[0-7]{3,4}$/.test(item) && items.slice(index + 1).some(value => /^Created\s/.test(value)) &&
            (/^\d[\d,.]*\s*(?:B|KB|MB|GB|TB)(?:\s|$)/i.test(items[index + 1] || '') || /^Created\s/.test(items[index + 1] || ''));
        if (permission) {
            field.className = 'statusPermission';
            field.append(createElement(KeyRound, {'aria-hidden':'true'}));
        }
        field.append(document.createTextNode(item));
        field.title = permission ? 'Permissions (octal): ' + item :
            /^\d[\d,.]*\s*(?:B|KB|MB|GB|TB)(?:\s|$)/i.test(item) ? 'Size: ' + item :
            /^Created\s/.test(item) ? 'Created: ' + item.slice(8) :
            /^Modified\s/.test(item) ? 'Last modified: ' + item.slice(9) :
            /^\d+\s*×\s*\d+/.test(item) ? 'Image dimensions: ' + item : item;
        content.append(field);
    });
    details.removeAttribute('title');
    details.replaceChildren(content);
}

export function metadataDates(info) {
    const created = info.createdAt != null ? formatDateTime(info.createdAt) : info.created;
    const modified = info.modifiedAt != null ? formatDateTime(info.modifiedAt) : info.modified;
    const same = info.createdAt != null && info.modifiedAt != null
        ? Number(info.createdAt) === Number(info.modifiedAt)
        : !!info.created && !!info.modified && info.created === info.modified;
    return ['Created ' + created, ...(same ? [] : ['Modified ' + modified])];
}

export function metadata(info) {
    return [numericPermission(info), info.size, ...metadataDates(info)].join(statusSeparator);
}
