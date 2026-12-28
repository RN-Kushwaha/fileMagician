import { request, fileEvents } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';

// Share only in-flight reads. A refresh starts a new generation even if an older read is pending.
const pending = new Map();
const waiting = [];
let active = 0;

// Restoring a deeply expanded tree should leave capacity for other interactions.
async function fetchFolder(url) {
    if (active >= 6) await new Promise(resolve => waiting.push(resolve));
    else active++;
    try {
        return await request(url);
    } finally {
        const next = waiting.shift();
        if (next) next();
        else active--;
    }
}

function read(url, refresh) {
    if (!refresh && pending.has(url)) return pending.get(url);
    const load = fetchFolder(url).finally(() => {
        if (pending.get(url) === load) pending.delete(url);
    });
    pending.set(url, load);
    return load;
}

export function invalidateFolders() { pending.clear(); }
fileEvents.addEventListener('pathchange', invalidateFolders);

export async function folderNodes(id, refresh = false) {
    const result = await read(routeUrl('files', {operation:'get_node', id:id === '/' ? '#' : id}), refresh);
    // The tree and ancestor columns use different sort orders.
    return id === '/' ? {name:result[0].text, nodes:result[0].children.slice()} : {nodes:result.slice()};
}

export async function folderListing(id, refresh = false) {
    const result = await read(routeUrl('uploads', {directory:id, compact:'1'}), refresh);
    return {
        info:result.info,
        folders:result.folders.map(item => ({...item})),
        files:result.files.map(item => ({...item, name:item.id.split('/').at(-1), size:item.metadata.sizeByte})),
    };
}
