/** Share internal drag state between the explorer and folder views. */
import { decide } from '../../../Shared/Scripts/panels.js';
import { fail, mutate, notify } from '../../../Shared/Scripts/api.js';

let dragged;
const highlighted = new Set();
const folderTargets = new WeakMap();
let refresh = () => {};
let onDragStart = () => {};

export function configureFileDrag(onChange, onStart = () => {}) { refresh = onChange; onDragStart = onStart; }
export function isInternalFileDrag() { return !!dragged?.length; }

function highlight(element) {
    for (const other of highlighted) {
        if (other !== element) { other.classList.remove('fileDropTarget'); highlighted.delete(other); }
    }
    element.classList.add('fileDropTarget');
    highlighted.add(element);
}

function folderAtPoint(x, y, container) {
    const shield = document.getElementById('folderDragLayer');
    const pointerEvents = shield?.style.pointerEvents;
    if (shield) shield.style.pointerEvents = 'none';
    let element = document.elementFromPoint(x, y);
    if (shield) shield.style.pointerEvents = pointerEvents;
    while (element && container.contains(element)) {
        if (folderTargets.has(element)) return element;
        element = element.parentElement;
    }
}

/** Update feedback as columns move under a stationary pointer. */
export function highlightFileDropAt(x, y, container) {
    const element = folderAtPoint(x, y, container);
    if (element) highlight(element);
}

/** WebKit can retain the old native target after horizontal scrolling. */
export function retargetFileDrop(event, container) {
    if (!isInternalFileDrag()) return false;
    const element = folderAtPoint(event.clientX, event.clientY, container);
    const target = element && folderTargets.get(element);
    if (!target || !target.accepts(event)) return false;
    moveOnDrop(event, element, target.destination);
    return true;
}

export function makeFileDraggable(element, paths) {
    element.draggable = true;
    element.addEventListener('dragstart', event => {
        event.stopPropagation();
        const ids = [...new Set(paths())].filter(id => id && id !== '/');
        if (!ids.length || !event.dataTransfer) { event.preventDefault(); return; }
        dragged = ids;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', ids.join('\n'));
        onDragStart();
    });
    element.addEventListener('dragend', () => {
        dragged = undefined;
        for (const target of highlighted) target.classList.remove('fileDropTarget');
        highlighted.clear();
    });
}

async function moveOnDrop(event, element, destination) {
    event.preventDefault();
    event.stopPropagation();
    element.classList.remove('fileDropTarget');
    highlighted.delete(element);
    const ids = dragged.slice();
    dragged = undefined;
    const parent = destination();
    if (ids.some(id => parent === id || parent.startsWith(id + '/'))) {
        notify('An item cannot be moved into itself or one of its folders.', true);
        return;
    }
    const parentOf = id => id.slice(0, Math.max(0, id.lastIndexOf('/'))) || '/';
    const moves = ids.filter(id => parentOf(id) !== parent);
    if (!moves.length) { notify('The selected items are already in this folder.', 'info'); return; }
    const subject = moves.length === 1 ? moves[0].split('/').at(-1) : moves.length + ' selected items';
    if (!await decide('Move ' + subject + ' to ' + (parent === '/' ? 'Workspace' : parent) + '?', 'Move', element,
        {x:event.clientX, y:event.clientY})) return;
    let completed = 0;
    const moved = [];
    try {
        for (const id of moves) {
            const result = await mutate('move_node', {id, parent});
            moved.push({from:id, to:result.id});
            completed++;
        }
        notify('Moved ' + (completed === 1 ? '1 item.' : completed + ' items.'));
    } catch (error) {
        if (completed) notify(completed + ' moved. ' + (error.message || 'Move failed.'), true);
        else fail(error);
    } finally { refresh(moved); }
}

/** A drop never moves anything until the user confirms it. */
export function makeFolderDropTarget(element, destination, accepts = () => true) {
    folderTargets.set(element, {destination, accepts});
    element.addEventListener('dragover', event => {
        if (!dragged?.length || !accepts(event)) return;
        event.preventDefault();
        event.stopPropagation();
        event.dataTransfer.dropEffect = 'move';
        highlight(element);
    });
    element.addEventListener('dragleave', event => {
        if (!element.contains(event.relatedTarget)) {
            element.classList.remove('fileDropTarget');
            highlighted.delete(element);
        }
    });
    element.addEventListener('drop', event => {
        if (dragged?.length && accepts(event)) return moveOnDrop(event, element, destination);
    });
}
