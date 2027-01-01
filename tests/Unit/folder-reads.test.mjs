/** Concurrent folder reads must share transport without sharing mutable UI state. */
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const fileEvents = new EventTarget();
const calls = [];
function request(url, data, {signal}) {
    return new Promise((resolve, reject) => calls.push({url, signal, resolve, reject}));
}
const context = vm.createContext({AbortController});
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
assert.equal(calls[0].url, 'files?operation=get_node&id=%23&page=0');
calls.shift().resolve({name:'Root', nodes:[{id:'a'}, {id:'b'}]});
(await column).nodes.reverse();
assert.equal((await root).nodes[0].id, 'a');

const data = {folders:[], files:[{id:'dir/item', metadata:{sizeByte:9}}]};
const detail = folderListing('dir');
const tree = folderNodes('dir');
assert.equal(calls.length, 1);
assert.equal(calls[0].url, 'files?operation=get_node&id=dir&details=1&page=0');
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
calls.shift().resolve({nodes:[]});
calls.shift().reject(new Error('offline'));
await stale;
await assert.rejects(current, /offline/);
const retry = folderNodes('dir');
calls.shift().resolve({nodes:[]});
await retry;

const branches = Array.from({length:9}, (_, index) => folderNodes('folder-' + index));
assert.equal(calls.length, 6);
for (const branch of branches) {
    calls.shift().resolve({nodes:[]});
    await branch;
}
assert.equal(calls.length, 0);

const controller = new AbortController();
const paged = folderListing('wide', false, controller.signal);
const shared = folderNodes('wide');
const first = calls.shift();
controller.abort();
assert.equal(first.signal.aborted, false);
first.resolve({files:[{id:'wide/one',metadata:{sizeByte:1024}}], folders:[], info:{sizeByte:1024}, next:1, snapshot:'rev'});
await new Promise(resolve => setImmediate(resolve));
assert.match(calls[0].url, /page=1&snapshot=rev/);
calls.shift().resolve({files:[],folders:[{id:'wide/dir',folder:true}],info:{sizeByte:0},snapshot:'rev'});
assert.equal((await paged).info.size,'1 KB');
assert.equal((await shared).nodes.length,2);

const obsolete = new AbortController();
const read = folderListing('leaving',false,obsolete.signal);
const last = calls.shift();
obsolete.abort();
assert.equal(last.signal.aborted,true);
last.reject(new Error('cancelled'));
await assert.rejects(read,/cancelled/);

const pages = [];
const watch = folderListing('pages', false, undefined, page => pages.push(page));
const other = folderListing('pages', false, undefined, page => { page.files[0].checked = true; });
calls.shift().resolve({files:[{id:'pages/a',metadata:{sizeByte:3}}],folders:[],info:{sizeByte:3},next:1,snapshot:'abc'});
await new Promise(resolve => setImmediate(resolve));
assert.equal(pages.length,1);
assert.equal(pages[0].files[0].checked,undefined);
assert.equal(calls.length,1);
calls.shift().resolve({files:[{id:'pages/b',metadata:{sizeByte:4}}],folders:[],info:{sizeByte:4},snapshot:'abc'});
assert.equal((await watch).files.length,2);
assert.equal((await other).info.sizeByte,7);
assert.equal(pages[0].info.sizeByte,3);
assert.equal(pages[0].files.length,1);

for (const invalidate of [false,true]) {
    const changed = folderListing('pages',false,undefined,() => {});
    calls.shift().resolve({files:[],folders:[],info:{sizeByte:0},next:1,snapshot:'old'});
    await new Promise(resolve => setImmediate(resolve));
    if (invalidate) fileEvents.dispatchEvent(new Event('pathchange'));
    calls.shift().resolve({files:[],folders:[],info:{sizeByte:0},snapshot:invalidate ? 'old':'new'});
    await assert.rejects(changed,/folder/i);
}
