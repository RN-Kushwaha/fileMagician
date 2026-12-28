/** Concurrent folder reads must share transport without sharing mutable UI state. */
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const fileEvents = new EventTarget();
const calls = [];
function request(url) {
    return new Promise((resolve, reject) => calls.push({url, resolve, reject}));
}
const context = vm.createContext({});
const source = await readFile(new URL('../../src/Modules/Files/Scripts/folderReads.js', import.meta.url), 'utf8');
const module = new vm.SourceTextModule(source, {context});
await module.link(async name => {
    const exports = name.endsWith('api.js') ? {request, fileEvents}
        : {routeUrl:(route, args) => route + '?' + new URLSearchParams(args)};
    return new vm.SyntheticModule(Object.keys(exports), function () {
        for (const [key, value] of Object.entries(exports)) this.setExport(key, value);
    }, {context});
});
await module.evaluate();
const {folderNodes, folderListing} = module.namespace;
const root = folderNodes('/');
const column = folderNodes('/');
assert.equal(calls.length, 1);
assert.equal(calls[0].url, 'files?operation=get_node&id=%23');
calls.shift().resolve([{text:'Root', children:[{id:'a'}, {id:'b'}]}]);
(await column).nodes.reverse();
assert.equal((await root).nodes[0].id, 'a');

const data = {folders:[], files:[{id:'dir/item', metadata:{sizeByte:9}}]};
const detail = folderListing('dir');
const tree = folderNodes('dir');
assert.equal(calls.length, 1);
assert.equal(calls[0].url, 'files?operation=get_node&id=dir&details=1');
calls.shift().resolve(data);
assert.equal((await tree).nodes[0].text, 'item');
assert.equal((await detail).files[0].size, 9);
const old = folderListing('dir');
const fresh = folderListing('dir', true);
assert.equal(calls.length, 2);
calls.shift().resolve(data);
await old;
const joined = folderListing('dir');
assert.equal(calls.length, 1);
calls.shift().resolve(data);
(await fresh).files[0].checked = true;
const file = (await joined).files[0];
assert.equal(file.checked, undefined);
assert.equal(file.name, 'item');
assert.equal(file.size, 9);

const stale = folderNodes('dir');
fileEvents.dispatchEvent(new Event('pathchange'));
const current = folderNodes('dir');
assert.equal(calls.length, 2);
calls.shift().resolve([]);
calls.shift().reject(new Error('offline'));
await stale;
await assert.rejects(current, /offline/);
const retry = folderNodes('dir');
calls.shift().resolve([]);
await retry;

const branches = Array.from({length:9}, (_, index) => folderNodes('folder-' + index));
assert.equal(calls.length, 6);
for (const branch of branches) {
    calls.shift().resolve([]);
    await branch;
}
assert.equal(calls.length, 0);
