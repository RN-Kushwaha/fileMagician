import { rowWindow } from './rowWindow';
import { folderNodes, invalidateFolders, listingNodes, parentOf } from './folderReads.js';
import { projectId } from '../../../Shared/Scripts/routes.js';
import { makeFileDraggable, makeFolderDropTarget } from './drag.js';
/**
 * Build the file tree on demand and remember expanded folders for this session. Route
 * keyboard, menu and drag actions through the same workspace operations.
 */
import { showPanel, hidePanel, decide } from '../../../Shared/Scripts/panels.js';
import { ChevronRight, Ellipsis, File, Folder, FolderOpen, Bookmark, FilePlus2, FolderPlus, ClipboardPaste, FileArchive, Pencil, Scissors, Copy, Trash2, Link2, createElement } from 'lucide';
import { fail, mutate, notify } from '../../../Shared/Scripts/api.js';
import { addBookmark } from '../../Activity/Scripts/shortcuts.js';
import { fileIcon } from './file-icon.js';
import { copyLinks, copyPathActions } from './clipboard.js';
import { showSkeleton } from '../../../Shared/Scripts/loading.js';
import { dismissContextMenu } from '../../../Shared/Scripts/overlay-motion.js';

interface Entry {
    id: string;
    text: string;
    type: 'file' | 'default';
}
export interface TreeNode extends Entry {
    parent: string;
}

const tree = document.querySelector<HTMLElement>('#fileTree')!;
const menu = document.querySelector<HTMLElement>('#actions')!;
const search = document.querySelector<HTMLInputElement>('#searchString')!;
const dialog = document.querySelector<HTMLElement>('#nameDialog')!;
const name = dialog.querySelector('input')!;
const treeScope = projectId ? '.' + projectId : '';
const expandedKey = 'explorer.expanded' + treeScope;
const selectionKey = 'explorer.selection' + treeScope;
const expanded = new Set<string>(JSON.parse(sessionStorage.getItem(expandedKey) ?? '["/"]'));
const children = new Map<string, Entry[]>();
const nodes = new Map<string, TreeNode>();
const pendingLoads = new Map<string, {generation: number; promise: Promise<void>}>();
let selected = '/';
let version = 0;
let showHidden = localStorage.getItem('folderHidden') === 'true';
let clipboard: { id: string; copy: boolean } | undefined;
let onSelect: (node: TreeNode) => Promise<void>;
interface Change { from?: string; to?: string }
let onChange: (parents?: Set<string>, changes?: Change[]) => Promise<unknown> | void;
let updating = false;

export function hasNode(id: string) {
    return nodes.has(id);
}

const collator = new Intl.Collator(undefined, {numeric: true});

function isShown(entry: Entry): boolean {
    return showHidden || !entry.text.startsWith('.');
}

async function load(id: string, generation: number, restoreExpanded = true) {
    // Let the file pane start a matching detail read in this turn.
    await Promise.resolve();
    if (generation !== version) return;
    const result = await folderNodes(id);
    if (generation !== version) return;
    if (id === '/') {
        children.clear();
        nodes.clear();
        nodes.set('/', {id: '/', text: result.name, type: 'default', parent: '/'});
    }
    const entries: Entry[] = result.nodes;
    storeBranch(id, entries);
    // Expand all has its own bounded traversal. Do not recursively fetch the same branches.
    if (!restoreExpanded) return;
    await Promise.all(entries.filter(e => e.type !== 'file' && expanded.has(e.id))
        .map(e => requestLoad(e.id, generation)));
}

function storeBranch(id: string, entries: Entry[]) {
    entries.sort((a, b) => a.type.localeCompare(b.type) || collator.compare(a.text, b.text));
    children.set(id, entries);
    for (const entry of entries) nodes.set(entry.id, {...entry, parent: id});
}

// Navigation from the file pane may finish before the tree ever requests this branch.
export function seedBranch(id: string, listing: Parameters<typeof listingNodes>[0]) {
    if (id !== '/' && nodes.has(id) && !children.has(id) && !pendingLoads.has(id)) {
        storeBranch(id, listingNodes(listing).nodes as Entry[]);
    }
}

/** Share concurrent branch requests and keep an explicit refresh free to start a new generation. */
function requestLoad(id: string, generation: number): Promise<void> {
    const existing = pendingLoads.get(id);
    if (existing?.generation === generation) return existing.promise;
    const pending = {generation, promise: Promise.resolve()};
    pending.promise = load(id, generation).finally(() => {
        if (pendingLoads.get(id) === pending) pendingLoads.delete(id);
    });
    pendingLoads.set(id, pending);
    return pending.promise;
}

/** Populate only missing ancestors when the right pane opens a deeper folder. */
async function loadRevealedPath(id: string, generation: number): Promise<void> {
    if (!children.has('/')) await requestLoad('/', generation);
    let parent = '/';
    if (id !== '/') {
        for (const part of id.split('/')) {
            if (generation !== version) return;
            if (!children.has(parent)) await requestLoad(parent, generation);
            if (generation !== version) return;
            const child = parent === '/' ? part : parent + '/' + part;
            // A newly created or externally changed folder may not be in the cached listing.
            if (!nodes.has(child)) await requestLoad(parent, generation);
            if (generation !== version || !nodes.has(child)) return;
            parent = child;
        }
    }
    if (!children.has(id) && nodes.has(id)) await requestLoad(id, generation);
    if (generation === version) render();
}

/** Ignore stale folder responses if a newer refresh starts while descendants are loading. */
async function refresh() {
    invalidateFolders();
    const generation = ++version;
    const finish = !tree.childElementCount || tree.hasAttribute('aria-busy')
        ? showSkeleton(tree, 'Loading Explorer', 6) : undefined;
    try {
        await requestLoad('/', generation);
    } finally {
        finish?.();
    }
    if (generation === version) render();
}

export function refreshTree() {
    refresh().catch(fail);
}

export function fileChange(operation: string, data: {id?: string}, result: {id?: string}): Change {
    if (operation === 'delete_node') return {from:data.id};
    if (!result.id || operation === 'extract') return {};
    return {from:['rename_node','move_node'].includes(operation) ? data.id : undefined, to:result.id};
}

// Re-read only known, affected parents. A removed subtree or overlapping refresh
// needs the full traversal so no descendant survives under an obsolete path.
async function reconcile(changes: Change[]) {
    if (updating || pendingLoads.size || !children.has('/') || !changes.length) return false;
    const parents = new Set<string>();
    for (const {from,to} of changes) {
        if (!from && !to) return false;
        if (from) {
            if (children.has(from) || from === selected || selected.startsWith(from + '/')) return false;
            parents.add(parentOf(from));
        }
        if (to) parents.add(parentOf(to));
    }
    if (parents.size > 16) return false;
    const branches = [...parents].filter(id => children.has(id) || (expanded.has(id) && nodes.has(id)));
    updating = true;
    invalidateFolders();
    const generation = ++version;
    try {
        // Start the pane first. Its in-flight detail request also supplies the tree.
        const [, results] = await Promise.all([onChange(parents, changes), Promise.all(branches.map(async id =>
            ({id, entries:(await folderNodes(id)).nodes as Entry[]})))]);
        if (generation !== version) return true;
        const removed: string[] = [];
        for (const {id,entries} of results) {
            const types = new Map(entries.map(entry => [entry.id, entry.type]));
            for (const old of children.get(id) ?? []) {
                if (types.get(old.id) === old.type) continue;
                if (children.has(old.id) || old.id === selected) return false;
                removed.push(old.id);
            }
        }
        for (const id of removed) nodes.delete(id);
        for (const {id,entries} of results) storeBranch(id,entries);
        render();
        return true;
    } catch {
        // Retry through the normal refresh path, which reports persistent errors.
        return generation !== version;
    } finally {
        updating = false;
    }
}

export async function refreshChanges(changes: Change[]) {
    try {
        if (!await reconcile(changes)) {
            await Promise.all([refresh(), onChange()]);
        }
    } catch (error) { fail(error); }
}

function remember() {
    sessionStorage.setItem(expandedKey, JSON.stringify([...expanded]));
}

function toggle(id: string) {
    if (expanded.has(id)) expanded.delete(id);
    else expanded.add(id);
    remember();
    render();
    if (expanded.has(id) && !children.has(id)) requestLoad(id, version).then(render).catch(fail);
}

/** Follow right-pane navigation even when the destination has not been expanded yet. */
export function revealFolder(id: string, folder = id) {
    selected = id;
    sessionStorage.setItem(selectionKey, id);
    expanded.add('/');
    let path = '';
    if (folder !== '/') {
        for (const part of folder.split('/')) {
            path = path ? path + '/' + part : part;
            expanded.add(path);
        }
    }
    remember();
    if (children.has(folder)) render();
    else loadRevealedPath(folder, version).catch(fail);
}

function select(node: TreeNode) {
    selected = node.id;
    sessionStorage.setItem(selectionKey, selected);
    if (node.type !== 'file' && !expanded.has(node.id)) toggle(node.id);
    else render();
    onSelect(node).catch(fail);
}

function button(label: string, action?: () => void) {
    const item = document.createElement('button');
    item.title = label;
    item.setAttribute('aria-label', label);
    if (action) item.onclick = action;
    return item;
}

function row(node: TreeNode, level: number, match: boolean, open: boolean) {
    const {id, text, type} = node;
    const item = document.createElement('div');
    item.className = 'entry';
    item.dataset.id = id;
    item.style.paddingInlineStart = level * 6 + 'px';
    if (id === selected) item.setAttribute('aria-current', 'true');
    if (type !== 'file') {
        const arrow = button('Toggle ' + text);
        arrow.className = 'entry-toggle';
        arrow.setAttribute('aria-expanded', String(open));
        arrow.append(createElement(ChevronRight));
        item.append(arrow);
        makeFolderDropTarget(item, () => id);
    }
    const label = button(text);
    label.className = 'entry-name';
    const caption = document.createElement(match ? 'mark' : 'span');
    caption.textContent = text;
    const icon = type === 'file' ? fileIcon(id) : createElement(open ? FolderOpen : Folder, {'aria-hidden':'true'});
    label.append(icon, caption);
    label.dataset.path = id;
    if (id !== '/') {
        makeFileDraggable(item, () => [id]);
        makeFileDraggable(label, () => [id]);
    }
    const more = button('Actions for ' + text);
    more.className = 'entry-actions';
    more.append(createElement(Ellipsis));
    item.append(label);
    if (type !== 'file') {
        item.classList.add('entry-folder');
        const controls = document.createElement('div');
        controls.className = 'entry-folder-actions';
        for (const [kind, title, glyph] of [
            ['file', 'New file', FilePlus2], ['default', 'New folder', FolderPlus],
        ] as const) {
            const create = button(title + ' in ' + text);
            create.dataset.create = kind;
            create.append(createElement(glyph, {'aria-hidden':'true'}));
            controls.append(create);
        }
        controls.append(more);
        item.append(controls);
        return item;
    }
    if (id !== '/') {
        const remove = button('Delete ' + text);
        remove.className = 'entry-delete';
        remove.append(createElement(Trash2, {'aria-hidden':'true'}));
        item.append(remove);
    }
    item.append(more);
    return item;
}

function eventNode(target: Element) {
    return nodes.get(target.closest<HTMLElement>('.entry')?.dataset.id ?? '');
}

tree.addEventListener('contextmenu', event => {
    const node = eventNode(event.target as Element);
    if (!node) return;
    event.preventDefault();
    actions(node, event.clientX, event.clientY);
});
tree.addEventListener('click', async event => {
    const control = (event.target as Element).closest('button');
    if (!control) return;
    const node = eventNode(control);
    if (!node) return;
    if (control.matches('.entry-name')) select(node);
    else if (control.matches('.entry-toggle')) toggle(node.id);
    else if (control.dataset.create) {
        const kind = control.dataset.create as Entry['type'];
        edit(node, kind === 'file' ? 'New file' : 'New folder', control, kind);
    } else if (control.matches('.entry-delete')) {
        if (await decide('Move ' + node.text + ' to private trash?', 'Move to trash', control)) {
            change('delete_node', {id:node.id}, node.parent);
        }
    } else {
        const rect = control.getBoundingClientRect();
        actions(node, rect.left, rect.bottom);
    }
});

interface TreeRow { node: TreeNode; depth: number; open: boolean; match: boolean }
const treeRows = rowWindow<TreeRow>(tree, document.getElementById('explorer')!,
    ({node, open}) => node.type + Number(open) + node.id,
    ({node, depth, match, open}) => row(node, depth, match, open),
    '.entry-name',
    (element, {node, match}) => {
        if (node.id === selected) element.setAttribute('aria-current', 'true');
        else element.removeAttribute('aria-current');
        const caption = element.querySelector('.entry-name > :last-child')!;
        if (caption.matches('mark') !== match || caption.textContent !== node.text) {
            const replacement = document.createElement(match ? 'mark' : 'span');
            replacement.textContent = node.text;
            caption.replaceWith(replacement);
        }
    });

function render() {
    const focused = tree.contains(document.activeElement) ? eventNode(document.activeElement!) : null;
    const query = search.value.trim().toLocaleLowerCase();
    const rows: TreeRow[] = [];
    function visit(id: string, depth: number) {
        const node = nodes.get(id)!;
        const open = expanded.has(id) || (!!query && children.has(id));
        rows.push({node, depth, open, match:!!query && node.text.toLocaleLowerCase().includes(query)});
        if (open) for (const child of children.get(id) ?? []) {
            if (isShown(child)) visit(child.id, depth + 1);
        }
    }
    if (nodes.size) visit('/', 0);
    const reveal = query ? rows.findIndex(row => row.match) : -1;
    treeRows.render(rows, undefined, false, reveal);
    if (focused && !tree.contains(document.activeElement)) {
        tree.querySelector<HTMLElement>(`[data-path="${CSS.escape(focused.id)}"]`)?.focus({preventScroll:true});
    }
    if (query && reveal >= 0) tree.querySelector('mark')?.scrollIntoView({block:'nearest'});
}

async function change(operation: string, fields: Record<string, string>, destination?: string) {
    try {
        const result = await mutate(operation, fields);
        const relocated = operation === 'rename_node' || operation === 'move_node';
        const affected = (id: string) => id === fields.id || id.startsWith(fields.id + '/');
        const follow = relocated && affected(selected);
        if (relocated || operation === 'delete_node') {
            for (const id of [...expanded]) {
                if (!affected(id)) continue;
                expanded.delete(id);
                if (relocated) expanded.add(result.id + id.slice(fields.id.length));
            }
            if (follow) selected = result.id + selected.slice(fields.id.length);
        }
        if (destination) expanded.add(destination);
        if (operation === 'move_node' || operation === 'delete_node') clipboard = undefined;
        remember();
        if (!follow && await reconcile([fileChange(operation, fields, result)])) return;
        await refresh();
        if (follow && nodes.has(selected)) select(nodes.get(selected)!);
        else if (!nodes.has(selected)) select(nodes.get(destination ?? '/') ?? nodes.get('/')!);
        else await onChange();
    } catch (error) { fail(error); }
}

function transfer(id: string, parent: string, copy: boolean) {
    return change(copy ? 'copy_node' : 'move_node', {id, parent}, parent);
}

export function askName(title: string, initial: string, submit: (value: string) => void, anchor = document.activeElement, label = 'Name') {
    dialog.querySelector('h2')!.textContent = title;
    dialog.querySelector('[data-name-label]')!.textContent = label;
    name.value = initial;
    dialog.querySelector('form')!.onsubmit = event => {
        event.preventDefault();
        hidePanel(dialog);
        submit(name.value);
    };
    showPanel(dialog, anchor);
    name.select();
}

function edit(node: TreeNode, title: string, anchor: Element | null, type?: Entry['type']) {
    askName(title, type ? '' : node.text, text => {
        const fields = {id: node.id, text};
        if (type) change('create_node', {...fields, type}, node.id);
        else change('rename_node', fields, node.parent);
    }, anchor);
}

function actions(node: TreeNode, x: number, y: number) {
    const anchor = tree.querySelector('[data-path="' + CSS.escape(node.id) + '"]');
    menu.replaceChildren();
    function add(label: string, action: () => void) {
        const entry = button(label, () => {
            menu.hidePopover();
            action();
        });
        const icons: Record<string, typeof File> = {'Bookmark':Bookmark, 'New file':FilePlus2, 'New folder':FolderPlus,
            'Paste':ClipboardPaste, 'Create ZIP':FileArchive, 'Rename':Pencil, 'Cut':Scissors, 'Copy':Copy,
            'Copy link':Link2, 'Delete':Trash2};
        if (icons[label]) entry.append(createElement(icons[label]));
        if (label === 'Copy link') entry.classList.add('menuSectionStart');
        if (label === 'Delete') entry.classList.add('menuSectionStart', 'danger');
        entry.append(document.createTextNode(label));
        menu.append(entry);
    }
    add('Bookmark', async () => {
        try {
            await addBookmark(node.id);
            notify('Bookmarked ' + node.text);
        } catch (error) { fail(error); }
    });
    add('Copy link', () => copyLinks([node.id]));
    menu.append(copyPathActions(() => [node.id]));
    if (node.type !== 'file') {
        add('New file', () => edit(node, 'New file', anchor, 'file'));
        add('New folder', () => edit(node, 'New folder', anchor, 'default'));
        const source = clipboard;
        if (source) add('Paste', () => transfer(source.id, node.id, source.copy));
    }
    if (node.id !== '/') {
        add('Create ZIP', () => {
            askName('Create ZIP', node.text + '.zip', text => {
                change('compress', {directory: node.parent, names: JSON.stringify([node.text]), text}, node.parent);
            }, anchor);
        });
        add('Rename', () => edit(node, 'Rename', anchor));
        add('Cut', () => { clipboard = {id: node.id, copy: false}; });
        add('Copy', () => { clipboard = {id: node.id, copy: true}; });
        add('Delete', async () => {
            if (await decide('Move ' + node.text + ' to private trash?', 'Move to trash', anchor)) {
                change('delete_node', {id: node.id}, node.parent);
            }
        });
    }
    menu.showPopover();
    menu.style.left = Math.max(0, Math.min(x, innerWidth - menu.offsetWidth - 8)) + 'px';
    menu.style.top = Math.max(0, Math.min(y, innerHeight - menu.offsetHeight - 8)) + 'px';
    menu.querySelector('button')?.focus();
}

export async function startTree(open: typeof onSelect, changed: typeof onChange) {
    onSelect = open;
    document.querySelector('#treeCollapse')!.addEventListener('click', () => {
        expanded.clear(); expanded.add('/'); remember(); render();
    });
    document.querySelector('#treeExpand')!.addEventListener('click', async () => {
        const generation = ++version;
        const queue = ['/'];
        let count = 0;
        try {
            while (queue.length && generation === version) {
                const id = queue.shift()!;
                expanded.add(id);
                await load(id, generation, false);
                if (generation !== version) return;
                queue.push(...(children.get(id) ?? []).filter(entry => entry.type !== 'file' && isShown(entry)).map(entry => entry.id));
                if (++count >= 500 && queue.length) {
                    notify('Expanded 500 folders. Open remaining folders individually.', 'info');
                    break;
                }
            }
            remember(); render();
        } catch (error) { fail(error); }
    });
    onChange = changed;
    search.oninput = render;
    window.addEventListener('storage', event => {
        if (event.key !== 'folderHidden') return;
        showHidden = event.newValue === 'true';
        if (nodes.size) render();
    });
    dismissContextMenu(menu);
    document.querySelector('#logoutForm')!.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        sessionStorage.removeItem(expandedKey);
        sessionStorage.removeItem(selectionKey);
    });
    await refresh();
}
