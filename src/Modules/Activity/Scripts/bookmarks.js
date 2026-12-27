/** Load the workspace's bookmark sidebar on demand. */
import { createElement, X } from 'lucide';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { byId, fail, notify, request } from '../../../Shared/Scripts/api.js';
import { showSkeleton } from '../../../Shared/Scripts/loading.js';
import { shortcutKey, browseShortcuts, changeShortcut } from './shortcuts.js';
import { fileIcon } from '../../Files/Scripts/file-icon.js';

const endpoint = routeUrl('activity');
const element = (tag, text = '') => {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
};
function button(text, action) {
    const control = element('button', text);
    control.type = 'button';
    control.onclick = () => Promise.resolve().then(action).catch(fail);
    return control;
}

export function startBookmarks(select, switchSidebar) {
    async function openPath(id) {
        const parts = id.split('/');
        const text = parts.pop() || 'Workspace';
        const data = await request(routeUrl('files', {operation:'get_content', id}));
        await select({id, text, type:data.type === 'folder' ? 'default' : 'file', parent:parts.join('/') || '/'});
    }
    const panel = byId('bookmarkPanel');
    const list = byId('sidebarBookmarkList');
    const pager = byId('sidebarBookmarkPager');
    let version = 0;

    async function load(page = 0) {
        const current = ++version;
        const query = new URLSearchParams({section:'bookmarks', page, q:''});
        const finish = showSkeleton(list, 'Loading bookmarks');
        pager.replaceChildren();
        try {
            const data = shortcutKey ? browseShortcuts('bookmarks', query, page) : await request(routeUrl('activity', query));
            if (current !== version || panel.hidden) return;
            if (!data.rows.length && page) return load(page - 1);
            list.replaceChildren();
            if (!data.rows.length) list.append(element('p', 'No bookmarks yet.'));
            for (const {path} of data.rows) {
                const row = element('div');
                const link = button(path, () => openPath(path));
                link.className = 'bookmarkPath';
                link.title = path;
                link.replaceChildren(fileIcon(path), element('span', path));
                const remove = button('Unbookmark', async () => {
                    if (shortcutKey) changeShortcut('unbookmark', path);
                    else await request(endpoint, {action:'unbookmark', id:path});
                    notify('Bookmark removed.');
                    if (!panel.hidden) await load(page);
                });
                remove.title = 'Remove bookmark for ' + path;
                remove.setAttribute('aria-label', remove.title);
                remove.replaceChildren(createElement(X, {'aria-hidden':'true'}));
                row.append(link, remove);
                list.append(row);
            }
            if (page) pager.append(button('Previous', () => load(page - 1)));
            if (data.more) pager.append(button('Next', () => load(page + 1)));
        } catch (error) {
            if (current === version && !panel.hidden) list.replaceChildren(element('p', error.message));
        } finally {
            finish();
        }
    }
    byId('sidebarBookmarks').onclick = () => {
        switchSidebar('sidebarBookmarks');
        load();
    };
}

