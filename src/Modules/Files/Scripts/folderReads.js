import { request, fileEvents } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';

export const parentOf = id => id.slice(0, Math.max(0,id.lastIndexOf('/'))) || '/';

// Share only in-flight reads. A refresh starts a new generation even if an older read is pending.
const pending = new Map();
const waiting = [];
let active = 0;

// Restoring a deeply expanded tree should leave capacity for other interactions.
async function fetchFolder(id, details, signal, first) {
    if (active >= 6) await new Promise(resolve => waiting.push(resolve));
    else active++;
    try {
        signal.throwIfAborted();
        const result = await request(nodeUrl(id, details), null, {signal});
        let next = result.next;
        // Keep the early page stable as the full listing grows. Tree readers only see the final snapshot.
        first(details && next != null ? {...result, info:{...result.info}, files:result.files.slice(), folders:result.folders.slice()} : null);
        while (next != null) {
            signal.throwIfAborted();
            const page = await request(nodeUrl(id, details, next, result.snapshot), null, {signal});
            if (page.snapshot !== result.snapshot || (page.next != null && page.next !== next + 1)) {
                throw new Error('Inconsistent folder listing. Refresh to try again.');
            }
            if (details) {
                result.files.push(...page.files);
                result.folders.push(...page.folders);
                result.info.sizeByte += page.info.sizeByte;
                result.info.totalFiles = result.files.length;
                result.info.folderCount = result.folders.length;
                result.info.size = displaySize(result.info.sizeByte);
            } else result.nodes.push(...page.nodes);
            next = page.next;
        }
        return result;
    } finally {
        const next = waiting.shift();
        if (next) next();
        else active--;
    }
}

function displaySize(bytes) {
    for (const unit of ['B','KB','MB','GB','TB']) {
        if (bytes < 1024 || unit === 'TB') return Math.round(bytes * 100) / 100 + ' ' + unit;
        bytes /= 1024;
    }
}

// Cancelling navigation must not abort a transport still needed by the tree or another pane.
function read(id, details, refresh, signal, preview) {
    signal?.throwIfAborted();
    const url = nodeUrl(id, details);
    let entry = !refresh && pending.get(url);
    if (!entry) {
        const controller = new AbortController();
        entry = {controller, readers:0};
        let first;
        entry.first = new Promise(resolve => { first = resolve; });
        entry.load = fetchFolder(id, details, controller.signal, first).finally(() => {
            if (pending.get(url) === entry) pending.delete(url);
        });
        pending.set(url, entry);
    }
    entry.readers++;
    const load = preview ? Promise.all([entry.load, entry.first.then(page => {
        if (page && !signal?.aborted && !entry.stale) preview(listing(page));
    })]).then(([result]) => {
        if (entry.stale) throw new Error('Folder changed during loading. Refresh to try again.');
        return result;
    }) : entry.load;
    if (!signal) return load;
    const cancel = () => {
        if (--entry.readers === 0) {
            if (pending.get(url) === entry) pending.delete(url);
            entry.controller.abort();
        }
    };
    signal.addEventListener('abort', cancel, {once:true});
    return load.finally(() => signal.removeEventListener('abort', cancel));
}

export function invalidateFolders() {
    for (const entry of pending.values()) entry.stale = true;
    pending.clear();
}
fileEvents.addEventListener('pathchange', invalidateFolders);

function nodeUrl(id, details, page = 0, snapshot) {
    // A literal top-level # must remain distinct from the root sentinel.
    const params = {operation:'get_node', id:id === '/' ? '#' : id};
    if (id === '#') params.literal = '1';
    if (details) params.details = '1';
    params.page = page;
    if (page) params.snapshot = snapshot;
    return routeUrl('files', params);
}

export function listingNodes(result) {
    const nodes = [...result.folders, ...result.files].map(item => ({
        id:item.id, text:item.name ?? item.id.split('/').at(-1),
        type:item.folder ? 'default' : 'file', children:!!item.folder,
    }));
    return {name:result.name, nodes};
}

export async function folderNodes(id, refresh = false) {
    if (!refresh && pending.has(nodeUrl(id, true))) return listingNodes(await read(id, true, false));
    const result = await read(id, false, refresh);
    return {name:result.name, nodes:result.nodes.slice()};
}

export async function folderListing(id, refresh = false, signal, preview) {
    return listing(await read(id, true, refresh, signal, preview));
}

function listing(result) {
    return {
        name:result.name, info:result.info,
        folders:result.folders.map(item => ({...item})),
        files:result.files.map(item => ({...item, name:item.id.split('/').at(-1), size:item.metadata.sizeByte})),
    };
}
