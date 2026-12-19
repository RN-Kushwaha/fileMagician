import { routeUrl } from './routes.js';
/**
 * Send same-origin requests, attach the CSRF token to writes and report errors. Notify
 * open editors when a file or parent folder moves or disappears.
 */
import { formatDateTime } from './datetime.js';
import { shortcutKey, changeShortcut, moveShortcuts } from '../../Storage/shortcuts.js';

export const csrf = document.querySelector('meta[name="csrf-token"]').content;
export const byId = id => document.getElementById(id);
export { notify, fail } from './toast.js';

export async function request(url, data, options = {}) {
    const response = await fetch(url, data ? {
        ...options, method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: new URLSearchParams(data)
    } : options);
    if (response.redirected) throw new Error('Session expired. Sign in again.');
    const result = await response.json();
    if (!response.ok || result.error) throw new Error(result.error || 'Operation failed.');
    if (shortcutKey && result.info?.path && url === routeUrl('files', {operation:'get_content', id:result.info.path})) {
        changeShortcut('open', result.info.path);
    }
    return result;
}

export const fileEvents = new EventTarget();
if (shortcutKey) fileEvents.addEventListener('pathchange', event => moveShortcuts(event.detail));

export async function mutate(operation, data) {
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
        byId('profileButton').before(refresh);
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
    byId('details').textContent = details;
    byId('line').textContent = '';
    if (panel !== 'docViewer') byId('docViewer').replaceChildren();
}

export function numericPermission(info) {
    const mode = String(info?.permission ?? '');
    return /^[0-7]{4}$/.test(mode) && mode[0] === '0' ? mode.slice(1) : mode || '—';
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
    return [info.size, numericPermission(info), ...metadataDates(info)].join(' · ');
}
