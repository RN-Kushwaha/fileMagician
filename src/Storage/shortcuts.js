import { routeUrl } from '../Shared/js/routes.js';
/** File-only mode stores relative paths and timestamps, never file contents. */
const scope = document.body.dataset.shortcutScope;
export const shortcutKey = scope ? 'fileMagician.shortcuts.v1:' + (document.body.dataset.routeBase || location.pathname) + ':' + scope : '';
const pageSize = 30;
let temporary;

export async function addBookmark(path) {
    if (shortcutKey) changeShortcut('bookmark', path);
    else {
        const response = await fetch(routeUrl('activity'), {
            method:'POST', headers:{'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content},
            body:new URLSearchParams({action:'bookmark', id:path})
        });
        if (response.redirected) throw new Error('Session expired. Sign in again.');
        const data = await response.json();
        if (!response.ok || data.error) throw new Error(data.error || 'Could not bookmark.');
    }
}

function validRows(rows) {
    if (!Array.isArray(rows)) return [];
    const seen = new Set();
    return rows.filter(row => {
        if (typeof row?.path !== 'string' || !row.path || row.path.length > 2048 ||
            !Number.isSafeInteger(row.at) || seen.has(row.path)) return false;
        seen.add(row.path);
        return true;
    }).map(({path, at}) => ({path, at}));
}

function read() {
    if (temporary) return temporary;
    let raw;
    try {
        raw = localStorage.getItem(shortcutKey);
    } catch {
        return temporary = {recent:[], bookmarks:[]};
    }
    let saved;
    try { saved = JSON.parse(raw); } catch { /* Ignore malformed browser data. */ }
    return {recent:validRows(saved?.recent).slice(0, 100), bookmarks:validRows(saved?.bookmarks)};
}

function save(lists) {
    try {
        localStorage.setItem(shortcutKey, JSON.stringify(lists));
        temporary = undefined;
    } catch {
        // A full or blocked store must not interrupt editing.
        temporary = lists;
    }
}

export function changeShortcut(action, path) {
    const lists = read();
    const row = {path, at:Math.floor(Date.now()/1000)};
    if (action === 'open') {
        lists.recent = [row, ...lists.recent.filter(item => item.path !== path)].slice(0, 100);
    } else if (action === 'clearRecent') {
        lists.recent = [];
    } else {
        lists.bookmarks = lists.bookmarks.filter(item => item.path !== path);
        if (action === 'bookmark') lists.bookmarks.unshift(row);
    }
    save(lists);
}

export function moveShortcuts({from, to}) {
    const lists = read();
    let changed = false;
    for (const key of ['bookmarks','recent']) {
        lists[key] = validRows(lists[key].flatMap(row => {
            if (row.path !== from && !row.path.startsWith(from + '/')) return [row];
            changed = true;
            return to ? [{path:to + row.path.slice(from.length), at:row.at}] : [];
        }));
    }
    if (changed) save(lists);
}

export function browseShortcuts(section, query, page) {
    const lists = read();
    const starred = new Set(lists.bookmarks.map(row => row.path));
    const term = query.get('q').toLowerCase();
    const from = Number(query.get('from') ?? -Infinity);
    const until = Number(query.get('until') ?? Infinity);
    const matches = lists[section].filter(row =>
        row.at >= from && row.at < until && row.path.toLowerCase().includes(term));
    const sort = query.get('sort');
    if (sort === 'path' || sort === 'at') {
        const direction = query.get('direction') === 'asc' ? 1 : -1;
        matches.sort((a, b) => direction * (sort === 'at' ? a.at - b.at :
            a.path.localeCompare(b.path, 'en', {sensitivity:'base'})) || b.at - a.at);
    }
    const start = page * pageSize;
    const rows = matches.slice(start, start + pageSize).map(row => ({...row, starred:starred.has(row.path)}));
    return {rows, more: matches.length > start + pageSize, temporary:!!temporary};
}
