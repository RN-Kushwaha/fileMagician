/** Exercise internal drag confirmation without a web server. */
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const calls = [], messages = [], refreshes = [];
let answer, failId;
const listeners = new Map();
const context = vm.createContext({document:{addEventListener(type, listener) {
    assert.equal(listeners.has(type), false);
    listeners.set(type, listener);
}}});
const source = await readFile(new URL('../../src/Modules/Files/Scripts/drag.js', import.meta.url), 'utf8');
const module = new vm.SourceTextModule(source, {context});
await module.link(async specifier => {
    const exports = specifier.endsWith('panels.js')
        ? {decide: () => new Promise(resolve => { answer = resolve; })}
        : {mutate: async (operation, data) => { calls.push([operation, data.id, data.parent]); if (data.id === failId) throw new Error('collision'); return {id:data.parent + '/' + data.id.split('/').at(-1)}; },
            notify: message => messages.push(message), fail: error => { throw error; }};
    return new vm.SyntheticModule(Object.keys(exports), function () {
        for (const [name, value] of Object.entries(exports)) this.setExport(name, value);
    }, {context});
});
await module.evaluate();
const {configureFileDrag, isInternalFileDrag, makeFileDraggable, makeFolderDropTarget} = module.namespace;
configureFileDrag(moves => refreshes.push(moves));

function element() {
    const classes = new Set();
    return {
        draggable:false,
        classList:{add: value => classes.add(value), remove: value => classes.delete(value), contains: value => classes.has(value)},
        contains: () => false,
        emit(type, extra = {}) {
            const event = {target:this, dataTransfer:{setData() {}, effectAllowed:'', dropEffect:''},
                preventDefault() { this.prevented = true; }, stopPropagation() {}, ...extra};
            return {event, result:listeners.get(type)?.(event)};
        },
    };
}

const sourceElement = element(), target = element();
makeFileDraggable(sourceElement, () => ['one.txt', 'folder/two.txt']);
makeFolderDropTarget(target, () => 'destination');
sourceElement.emit('dragstart');
assert.equal(isInternalFileDrag(), true);
const over = target.emit('dragover', {target:{parentElement:target}});
assert.equal(over.event.prevented, true);
assert.equal(target.classList.contains('fileDropTarget'), true);
let pending = target.emit('drop').result;
assert.equal(calls.length, 0, 'nothing moves before confirmation');
answer(false);
await pending;
assert.equal(calls.length, 0, 'cancelling does not move files');
assert.equal(target.classList.contains('fileDropTarget'), false);
assert.equal(isInternalFileDrag(), false);

sourceElement.emit('dragstart');
pending = target.emit('drop').result;
answer(true);
await pending;
assert.deepEqual(calls, [['move_node','one.txt','destination'], ['move_node','folder/two.txt','destination']]);
assert.equal(refreshes[0].length, 2);
assert.equal(messages.at(-1), 'Moved 2 items.');

const folder = element(), descendant = element();
makeFileDraggable(folder, () => ['folder']);
makeFolderDropTarget(descendant, () => 'folder/child');
folder.emit('dragstart');
await descendant.emit('drop').result;
assert.match(messages.at(-1), /cannot be moved into itself/);
assert.equal(calls.length, 2);

const batch = element();
makeFileDraggable(batch, () => ['ok.txt', 'fail.txt', 'later.txt']);
failId = 'fail.txt';
batch.emit('dragstart');
pending = target.emit('drop').result;
answer(true);
await pending;
assert.equal(calls.at(-1)[1], 'fail.txt', 'stop after a failed move');
assert.match(messages.at(-1), /1 moved.*collision/);
assert.equal(refreshes.at(-1).length, 1, 'refresh after a partial move');

const alreadyThere = element(), root = element();
makeFileDraggable(alreadyThere, () => ['one.txt']);
makeFolderDropTarget(root, () => '/');
alreadyThere.emit('dragstart');
root.emit('dragover');
assert.equal(root.classList.contains('fileDropTarget'), true);
alreadyThere.emit('dragend');
assert.equal(root.classList.contains('fileDropTarget'), false, 'cancelled drags clear highlights');
alreadyThere.emit('dragstart');
await root.emit('drop').result;
assert.match(messages.at(-1), /already in this folder/);
