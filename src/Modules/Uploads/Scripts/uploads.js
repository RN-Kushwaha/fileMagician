import { rowWindow } from '../../Files/Scripts/rowWindow';
import { folderNodes, folderListing, parentOf } from '../../Files/Scripts/folderReads.js';
import { projectId, routeUrl, withSettingsState } from '../../../Shared/Scripts/routes.js';
import { configureFileDrag, highlightFileDropAt, isInternalFileDrag, makeFileDraggable, makeFolderDropTarget, retargetFileDrop } from '../../Files/Scripts/drag.js';
/** Folder navigation, selection, toolbar actions and external file drops. */
import {
    createElement, ArrowLeft, ArrowRight, ArrowUp, ArrowDown, SlidersHorizontal, List, LayoutGrid, Columns3,
    Folder, FolderPlus, FilePlus2, Upload, Copy, FolderInput, Pencil, Trash2, LockKeyhole,
    FileArchive, ArchiveRestore, Link2, ChevronDown, Search, Download, ChevronRight, EllipsisVertical, ListChecks, Scissors, ClipboardPaste, Bookmark, FolderOpen, SquareCheck
} from 'lucide';
import { decide } from '../../../Shared/Scripts/panels.js';
import { askName, fileChange, refreshChanges, refreshTree, seedBranch } from '../../Files/Scripts/tree.ts';
import { byId, csrf, fail, fileEvents, metadata, metadataDates, mutate, notify, numericPermission, placeRefreshButton, request, setStatusDetails, show, statusSeparator } from '../../../Shared/Scripts/api.js';
import { showSkeleton } from '../../../Shared/Scripts/loading.js';
import { dismissContextMenu } from '../../../Shared/Scripts/overlay-motion.js';
import { fileIcon } from '../../Files/Scripts/file-icon.js';
import { mediaPreview } from '../../Files/Scripts/media-preview.js';
import { copyLinks, copyPathActions } from '../../Files/Scripts/clipboard.js';
import { formatDateTime, dateTimeLabel } from '../../../Shared/Scripts/datetime.js';
import { addBookmark } from '../../Activity/Scripts/shortcuts.js';
import { writeLocalPreference } from '../../../Shared/Scripts/preferences.js';
import { openBatch } from '../../Editor/Scripts/saveReview.js';

const list = byId('fileLists'), browser = byId('folderBrowser'), ancestors = byId('folderAncestors');
const all = byId('selectAll'), search = byId('folderSearch');
const folderMenu = byId('folderMore'), folderMenuButton = byId('folderMoreButton');
const itemActions = [list, byId('folderItemActions'), byId('folderSelection'), byId('folderTools'), byId('folderCreateTools')];
const views = {list:List, grid:LayoutGrid, columns:Columns3};
const browserHistory = window.history;
const trail = browserHistory.state?.workspace?.trail ?? crypto.randomUUID();
const trailKey = 'fileMagician.navigation.' + document.body.dataset.routeBase + (projectId ? ':' + projectId : '');
let lastIndex = browserHistory.state?.workspace?.index ?? 0;
try {
    const saved = JSON.parse(sessionStorage.getItem(trailKey));
    if (saved?.trail === trail) lastIndex = Math.max(lastIndex, saved.lastIndex);
} catch { /* The current document still tracks its navigation. */ }
let directory = '/', entries = [], visible = [], listing = 0, columnVersion = 0;
let folderDetails = '', folderInfo;
function describeFolder(info) {
    const count = (n, label) => n + ' ' + label + (n === 1 ? '' : 's');
    return [count(info.folderCount, 'folder'), count(info.totalFiles, 'file'), metadata(info)].join(statusSeparator);
}
window.addEventListener('datetimechange', () => {
    if (folderInfo) folderDetails = describeFolder(folderInfo);
    if (!byId('uploader').hidden) updateSelection();
});
const sortKeys = ['name', 'size', 'modified', 'type'];
let sortKey = localStorage.getItem('folderSortKey') || 'name';
if (!sortKeys.includes(sortKey)) sortKey = 'name';
let sortOrder = localStorage.getItem('folderSortOrder') === 'desc' ? 'desc' : 'asc';
let typeFilter = 'all';
const nameCollator = new Intl.Collator(undefined, {numeric:true, sensitivity:'base'});
let view = localStorage.getItem('folderView') || 'list';
if (!Object.hasOwn(views,view)) view = 'list';
let hiddenFiles = localStorage.getItem('folderHidden') === 'true';
let openNode, currentDirectory, selectionAnchor, clipboard, multiSelect = false;
const contextMenu = byId('folderContext');
const listWidthDefaults = {name:180, size:75, modified:220, type:85, permissions:80};
const listWidthMinimums = {name:100, size:48, modified:100, type:55, permissions:65};
let listWidths;
try { listWidths = JSON.parse(localStorage.getItem('fileListColumnWidths') || '{}'); } catch { listWidths = {}; }
if (!listWidths || typeof listWidths !== 'object' || Array.isArray(listWidths)) listWidths = {};
function applyListWidth(key, value) {
    const width = Math.round(Math.max(listWidthMinimums[key], Math.min(1200, value)));
    list.style.setProperty('--file-col-' + key, width + 'px');
    if (key === 'name') list.classList.add('hasNameWidth');
    listWidths[key] = width;
    return width;
}
for (const key of Object.keys(listWidthDefaults)) if (Number.isFinite(listWidths[key])) applyListWidth(key, listWidths[key]);
function saveListWidths() {
    try { localStorage.setItem('fileListColumnWidths', JSON.stringify(listWidths)); } catch { /* Resize still works for this session. */ }
}
function addListGrip(cell, key, label) {
    const grip = document.createElement('span');
    grip.className = 'listColumnGrip';
    grip.tabIndex = 0;
    grip.setAttribute('role', 'separator');
    grip.setAttribute('aria-label', 'Resize ' + label + ' column');
    grip.setAttribute('aria-orientation', 'vertical');
    grip.setAttribute('aria-valuemin', String(listWidthMinimums[key]));
    grip.setAttribute('aria-valuemax', '1200');
    const currentWidth = () => Math.round(cell.getBoundingClientRect().width || listWidthDefaults[key]);
    grip.setAttribute('aria-valuenow', String(listWidths[key] ?? listWidthDefaults[key]));
    grip.onfocus = () => grip.setAttribute('aria-valuenow', String(currentWidth()));
    const resize = value => grip.setAttribute('aria-valuenow', String(applyListWidth(key, value)));
    grip.onpointerdown = event => {
        if (event.button !== 0) return;
        event.preventDefault();
        event.stopPropagation();
        grip.setPointerCapture(event.pointerId);
        const start = event.clientX, width = currentWidth();
        const move = next => resize(width + next.clientX - start);
        const end = () => {
            grip.removeEventListener('pointermove', move);
            grip.removeEventListener('pointerup', end);
            grip.removeEventListener('pointercancel', end);
            saveListWidths();
        };
        grip.addEventListener('pointermove', move);
        grip.addEventListener('pointerup', end, {once:true});
        grip.addEventListener('pointercancel', end, {once:true});
    };
    grip.onkeydown = event => {
        if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
        event.preventDefault();
        event.stopPropagation();
        resize(event.key === 'Home' ? listWidthMinimums[key] : event.key === 'End' ? 1200 : currentWidth() + (event.key === 'ArrowLeft' ? -10 : 10));
        saveListWidths();
    };
    grip.ondblclick = event => {
        event.preventDefault();
        event.stopPropagation();
        delete listWidths[key];
        list.style.removeProperty('--file-col-' + key);
        if (key === 'name') list.classList.remove('hasNameWidth');
        grip.setAttribute('aria-valuenow', String(currentWidth()));
        saveListWidths();
    };
    cell.append(grip);
}
let columnWidths;
try { columnWidths = JSON.parse(localStorage.getItem('folderColumnWidths') || '{}'); } catch { columnWidths = {}; }
if (!columnWidths || typeof columnWidths !== 'object' || Array.isArray(columnWidths)) columnWidths = {};
export { parentOf };
const selected = () => visible.filter(file => file.checked);

function control(label, icon, action) {
    const button = document.createElement('button');
    button.title = label;
    button.setAttribute('aria-label', label);
    button.append(createElement(icon, {'aria-hidden':'true'}));
    button.onclick = action;
    return button;
}

function updateNavigation() {
    const entry = browserHistory.state?.workspace;
    byId('folderBack').disabled = !entry?.index;
    byId('folderForward').disabled = !entry || entry.trail !== trail || entry.index >= lastIndex;
    byId('folderUp').disabled = !entry || entry.id === '/';
}

export function recordLocation(id, type, historyIndex, draft = false) {
    fileEvents.dispatchEvent(new Event('workspaceviewchange'));
    const previous = browserHistory.state?.workspace;
    const linkedPath = draft ? parentOf(id) : id;
    const url = withSettingsState(routeUrl('manager', linkedPath === '/' ? {} : {open:linkedPath}));
    const replace = historyIndex !== undefined || (!browserHistory.state?.review && (!previous || previous.id === id || previous.draft));
    const index = replace ? previous?.index ?? 0 : previous.index + 1;
    browserHistory[replace ? 'replaceState' : 'pushState']({workspace:{trail,index,id,type,draft}}, '', url);
    if (!replace) lastIndex = index;
    try { sessionStorage.setItem(trailKey, JSON.stringify({trail,lastIndex})); } catch {}
    updateNavigation();
}

function changePath(from, to) {
    const entry = browserHistory.state?.workspace;
    if (!entry || (entry.id !== from && !entry.id.startsWith(from + '/'))) return;
    if (to) recordLocation(to + entry.id.slice(from.length), entry.type, entry.index, entry.draft);
    else recordLocation(parentOf(from), 'default', entry.index);
}
fileEvents.addEventListener('pathchange', ({detail}) => changePath(detail.from, detail.to));
fileEvents.addEventListener('discarddraft', ({detail}) => changePath(detail.id));

function visit(id, historyIndex) {
    return openNode({id, type:'default', parent:parentOf(id), historyIndex}).catch(fail);
}

function itemType(item) {
    if (item.folder) return 'Folder';
    const extension = extensionOf(item);
    return extension ? extension.toUpperCase() + ' file' : 'File';
}

function extensionOf(item) {
    if (item.folder) return '';
    const dot = item.name.lastIndexOf('.');
    return dot > 0 && dot < item.name.length - 1 ? item.name.slice(dot + 1).toLocaleLowerCase() : '';
}

function compareItems(a, b) {
    if (!!a.folder !== !!b.folder) return a.folder ? -1 : 1;
    let result = 0;
    if (sortKey === 'size' && !a.folder) result = (a.metadata?.sizeByte ?? a.size ?? 0) - (b.metadata?.sizeByte ?? b.size ?? 0);
    else if (sortKey === 'modified') result = (a.metadata?.modifiedAt ?? 0) - (b.metadata?.modifiedAt ?? 0) || String(a.metadata?.modified || '').localeCompare(String(b.metadata?.modified || ''));
    else if (sortKey === 'type' && !a.folder) result = nameCollator.compare(extensionOf(a), extensionOf(b));
    if (!result) result = nameCollator.compare(a.name, b.name) || a.name.localeCompare(b.name);
    return sortOrder === 'desc' ? -result : result;
}

function matchesType(item) {
    if (typeFilter === 'all') return true;
    if (typeFilter === 'folders') return !!item.folder;
    if (typeFilter === 'files') return !item.folder;
    if (typeFilter === 'no-extension') return !item.folder && !extensionOf(item);
    return !item.folder && typeFilter.startsWith('ext:') && extensionOf(item) === typeFilter.slice(4);
}

function updateTypeOptions() {
    const select = byId('folderTypeFilter');
    const extensions = [...new Set(entries.filter(item => !item.folder).map(extensionOf).filter(Boolean))].sort(nameCollator.compare);
    if (typeFilter.startsWith('ext:') && !extensions.includes(typeFilter.slice(4))) extensions.push(typeFilter.slice(4));
    select.replaceChildren();
    for (const [value, label] of [['all','All items'], ['folders','Folders only'], ['files','Files only'],
        ['no-extension','Files without an extension'], ...extensions.map(ext => ['ext:' + ext, '.' + ext])]) {
        const option = document.createElement('option');
        option.value = value;
        option.textContent = label;
        select.append(option);
    }
    select.value = typeFilter;
    byId('sortFilterButton').setAttribute('aria-pressed', String(typeFilter !== 'all'));
}

function changeSort(key, order, focusHeader = false) {
    sortKey = key;
    sortOrder = order;
    localStorage.setItem('folderSortKey', sortKey);
    localStorage.setItem('folderSortOrder', sortOrder);
    byId('folderSortKey').value = sortKey;
    byId('folderSortOrder').value = sortOrder;
    render();
    if (focusHeader) list.querySelector(`[data-sort="${sortKey}"]`)?.focus({preventScroll:true});
}

function selectedDetails(chosen) {
    if (!chosen.length) return folderDetails;
    if (chosen.length > 1) {
        const folders = chosen.filter(item => item.folder).length;
        const files = chosen.length - folders;
        const bytes = chosen.reduce((total, item) => total + (item.folder ? 0 : item.size || 0), 0);
        return [chosen.length + ' selected', files + (files === 1 ? ' file' : ' files'),
            folders + (folders === 1 ? ' folder' : ' folders'), bytes.toLocaleString() + ' B in files'].join(statusSeparator);
    }
    const item = chosen[0], info = item.metadata;
    if (!info) return item.name + statusSeparator + itemType(item);
    return [item.name, itemType(item), numericPermission(info), item.folder ? null : info.size, ...metadataDates(info)].filter(Boolean).join(statusSeparator);
}

function updateSelection() {
    const chosen = selected();
    const count = chosen.length;
    if (!byId('uploader').hidden) setStatusDetails(selectedDetails(chosen));
    all.setAttribute('aria-pressed', count > 0 && count === visible.length ? 'true' : 'false');
    all.title = count > 0 && count === visible.length ? 'Clear selection' : 'Select all';
    all.setAttribute('aria-label', all.title);
    all.disabled = !visible.length || list.hasAttribute('data-loading');
    for (const id of ['duplicateItem','renameItem','permissions']) byId(id).disabled = count !== 1;
    for (const id of ['deleteSelected','moveItems','compress']) byId(id).disabled = !count;
    byId('extract').disabled = !count || chosen.some(item => item.folder || !/\.(zip|tar|tgz|tar\.gz)$/i.test(item.name));
}

function syncSelection() {
    for (const row of list.querySelectorAll('.folderItem')) {
        const item = byPath.get(row.dataset.id);
        const checked = !!item?.checked;
        row.classList.toggle('selected', checked);
        row.querySelector('.itemName').setAttribute('aria-pressed', String(checked));
        row.querySelector('input').checked = checked;
    }
    updateSelection();
}

function selectItem(file, event) {
    const index = visible.indexOf(file);
    const anchor = visible.findIndex(item => item.id === selectionAnchor);
    if (event.shiftKey && anchor >= 0) {
        if (!event.metaKey && !event.ctrlKey) visible.forEach(item => { item.checked = false; });
        const [start, end] = [Math.min(index, anchor), Math.max(index, anchor)];
        visible.slice(start, end + 1).forEach(item => { item.checked = true; });
    } else if (event.metaKey || event.ctrlKey || multiSelect) {
        file.checked = !file.checked;
        selectionAnchor = file.id;
    } else {
        visible.forEach(item => { item.checked = item === file; });
        selectionAnchor = file.id;
    }
    syncSelection();
}

function openItem(file) {
    if (file.folder) visit(file.id);
    else openNode({id:file.id, text:file.name, type:'file', parent:directory}).catch(fail);
}

function itemDescription(file) {
    return view === 'columns' && file.folder && !multiSelect
        ? 'Open with one click or Enter. Use Command or Control and Shift for multiple selection.'
        : 'Select with click, or open with double-click or Enter. Use Command or Control and Shift for multiple selection.';
}

function clickItem(file, event) {
    if (view === 'columns' && file.folder && !multiSelect && !event.metaKey && !event.ctrlKey && !event.shiftKey) {
        // The first click opens the next column; ignore the second click of a double-click.
        if (event.detail <= 1) openItem(file);
        return;
    }
    selectItem(file, event);
}

function doubleClickItem(file, event) {
    if (!event.metaKey && !event.ctrlKey && !event.shiftKey && !(view === 'columns' && file.folder && !multiSelect)) openItem(file);
}

async function pasteItems(target = directory) {
    if (!clipboard?.items.length) return;
    const pending = clipboard;
    const {items, cut} = pending;
    let destinationEntries = entries;
    if (target !== directory) {
        try {
            const {files, folders} = await folderListing(target);
            destinationEntries = [...folders, ...files];
        } catch (error) { fail(error); return; }
    }
    const names = new Set(destinationEntries.map(item => item.name));
    const tasks = items.map(item => {
        let text = item.name;
        if (!cut && names.has(text)) {
            const dot = item.folder ? -1 : text.lastIndexOf('.');
            const stem = dot > 0 ? text.slice(0, dot) : text;
            const ext = dot > 0 ? text.slice(dot) : '';
            text = stem + '-copy' + ext;
            for (let index = 2; names.has(text); index++) text = stem + '-copy-' + index + ext;
        }
        names.add(text);
        return [cut ? 'move_node' : 'copy_node', {id:item.id, parent:target, text}];
    });
    const completed = await run(tasks, cut ? 'Moved.' : 'Copied.');
    if (clipboard === pending && cut) clipboard = completed < items.length ? {items:items.slice(completed), cut:true} : undefined;
}

function addContextAction(label, icon, action, className = '') {
    const button = control(label, icon, () => { contextMenu.hidePopover(); action(); });
    button.className = className;
    button.append(document.createTextNode(label));
    contextMenu.append(button);
}

function addContextCopyActions(paths) {
    addContextAction(paths.length === 1 ? 'Copy link' : 'Copy links', Link2, () => copyLinks(paths), 'menuSectionStart');
    contextMenu.append(copyPathActions(() => paths));
}

function openContext(x, y) {
    contextMenu.showPopover();
    contextMenu.style.left = Math.max(8, Math.min(x, innerWidth - contextMenu.offsetWidth - 8)) + 'px';
    contextMenu.style.top = Math.max(8, Math.min(y, innerHeight - contextMenu.offsetHeight - 8)) + 'px';
    contextMenu.querySelector('button')?.focus({preventScroll:true});
}

function showBreadcrumbContext(crumb, x, y) {
    contextMenu.hidePopover();
    contextMenu.replaceChildren();
    contextMenu.setAttribute('aria-label', 'Folder breadcrumb actions');
    addContextCopyActions([crumb.dataset.directory]);
    openContext(x, y);
}

function showContext(file, x, y) {
    if (file && !file.checked) {
        visible.forEach(item => { item.checked = item === file; });
        selectionAnchor = file.id;
        syncSelection();
    }
    contextMenu.hidePopover();
    contextMenu.replaceChildren();
    contextMenu.setAttribute('aria-label', 'Item actions');
    const add = addContextAction;
    const chosen = selected();
    if (file) {
        if (chosen.length === 1) add('Open', FolderOpen, () => openItem(file));
        if (chosen.length === 1 && !file.folder) add('Download', Download, () => { const link = document.createElement('a'); link.href = routeUrl('download', {id:file.id}); link.download = file.name; link.click(); });
        if (chosen.length === 1) add('Bookmark', Bookmark, () => addBookmark(file.id).then(() => notify('Bookmarked ' + file.name)).catch(fail));
        add('Cut', Scissors, () => { clipboard = {items:chosen.slice(), cut:true}; });
        add('Copy', Copy, () => { clipboard = {items:chosen.slice(), cut:false}; });
        if (chosen.length === 1) add('Duplicate', Copy, () => byId('duplicateItem').click());
        if (chosen.length === 1) add('Rename', Pencil, () => byId('renameItem').click());
        add('Move to folder', FolderInput, () => byId('moveItems').click());
        addContextCopyActions(chosen.map(item => item.id));
        add('Create ZIP', FileArchive, () => byId('compress').click());
        if (chosen.length === 1) add('Permissions', LockKeyhole, () => byId('permissions').click());
        if (chosen.every(item => !item.folder && /\.(zip|tar|tgz|tar\.gz)$/i.test(item.name))) add('Extract', ArchiveRestore, () => byId('extract').click());
        add('Delete', Trash2, () => removeItems(chosen), 'menuSectionStart danger');
    } else {
        add('New file', FilePlus2, () => byId('newFile').click());
        add('New folder', FolderPlus, () => byId('folderCreate').click());
        add('Upload files', Upload, () => byId('addFiles').click());
        addContextCopyActions([directory]);
    }
    if (clipboard?.items.length) {
        if (file?.folder && chosen.length === 1) add('Paste into folder', ClipboardPaste, () => pasteItems(file.id));
        else if (!file) add('Paste', ClipboardPaste, () => pasteItems());
    }
    openContext(x, y);
}

function itemRow(file) {
    const row = document.createElement('div');
    row.className = 'folderItem' + (file.checked ? ' selected' : '');
    row.dataset.id = file.id;
    const check = document.createElement('input');
    check.type = 'checkbox';
    check.className = 'folderCheck';
    check.tabIndex = -1;
    check.setAttribute('aria-hidden', 'true');
    check.value = file.id;
    check.checked = !!file.checked;
    check.setAttribute('aria-label', 'Select ' + file.name);
    const open = document.createElement('button');
    open.className = 'itemName';
    open.title = file.name;
    const draggedItems = () => {
        if (!file.checked) {
            visible.forEach(item => { item.checked = item === file; });
            selectionAnchor = file.id;
            syncSelection();
        }
        return selected().map(item => item.id);
    };
    makeFileDraggable(row, draggedItems);
    makeFileDraggable(open, draggedItems);
    if (file.folder) makeFolderDropTarget(row, () => file.id);
    open.setAttribute('aria-pressed', String(!!file.checked));
    open.setAttribute('aria-description', itemDescription(file));
    const caption = document.createElement('span');
    caption.textContent = file.name;
    if (file.thumbnail) {
        const image = new Image();
        image.loading = 'lazy';
        image.draggable = false;
        image.alt = '';
        image.src = routeUrl('download', {id:file.id, thumbnail:'1'});
        open.append(image);
    } else open.append(file.folder ? createElement(Folder) : fileIcon(file.name));
    open.append(caption);
    const remove = control('Delete ' + file.name, Trash2, null);
    remove.className = 'itemDelete';
    const nameCell = document.createElement('div');
    nameCell.className = 'itemNameCell';
    nameCell.append(open, remove);
    row.append(check, nameCell);
    const details = document.createElement('div');
    details.className = 'itemDetails';
    for (const [key, value] of Object.entries({
        size:file.folder ? '—' : file.metadata?.size || '—',
        modified:file.metadata?.modifiedAt != null ? formatDateTime(file.metadata.modifiedAt) : file.metadata?.modified || '—',
        type:itemType(file),
        permissions:numericPermission(file.metadata),
    })) {
        const cell = document.createElement('span');
        cell.className = 'itemDetail itemDetail-' + key;
        if (key === 'modified' && file.metadata?.modifiedAt != null) dateTimeLabel(cell, file.metadata.modifiedAt);
        else cell.textContent = value;
        cell.title = value;
        details.append(cell);
    }
    row.append(details);
    const actions = document.createElement('div');
    actions.className = 'folderItemActions';
    if (!file.folder && /\.(mp3|ogg|wav|mp4|webm)$/i.test(file.name)) {
        const tag = /\.(mp4|webm)$/i.test(file.name) ? 'video' : 'audio';
        actions.append(mediaPreview(tag, routeUrl('download', {id:file.id, preview:'1'}), file.name, true));
    }
    const size = document.createElement('small');
    size.textContent = file.folder ? 'Folder' : file.size.toLocaleString() + ' B';
    row.append(size);
    if (file.folder) actions.append(createElement(ChevronRight, {class:'folderArrow'}));
    else {
        const download = document.createElement('a');
        download.href = routeUrl('download', {id:file.id});
        download.download = file.name;
        download.title = 'Download ' + file.name;
        download.setAttribute('aria-label', download.title);
        download.append(createElement(Download));
        actions.append(download);
    }
    row.append(actions);
    return row;
}

let cachedHeader;
function listHeader() {
    if (cachedHeader?.sortKey === sortKey && cachedHeader.sortOrder === sortOrder) return cachedHeader.header;
    const header = document.createElement('div');
    header.className = 'fileListHeader';
    function heading(key, label, className) {
        const cell = document.createElement('span');
        cell.className = className;
        if (key === 'permissions') { cell.textContent = label; addListGrip(cell, key, label); return cell; }
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'sortHeader';
        button.dataset.sort = key;
        const active = sortKey === key;
        button.setAttribute('aria-label', 'Sort by ' + label + (active ? ', ' + (sortOrder === 'asc' ? 'ascending' : 'descending') : ''));
        button.setAttribute('aria-pressed', String(active));
        button.title = 'Sort by ' + label;
        const text = document.createElement('span');
        text.textContent = label;
        button.append(text);
        if (active) button.append(createElement(sortOrder === 'asc' ? ArrowUp : ArrowDown, {'aria-hidden':'true'}));
        button.onclick = () => changeSort(key, active && sortOrder === 'asc' ? 'desc' : 'asc', true);
        cell.append(button);
        addListGrip(cell, key, label);
        return cell;
    }
    const name = heading('name', 'Name', 'fileListNameHeading');
    const columns = document.createElement('div');
    columns.className = 'itemDetails';
    for (const [key, label] of [['size','Size'], ['modified','Last modified'], ['type','Type'], ['permissions','Permissions']]) {
        columns.append(heading(key, label, 'itemDetail itemDetail-' + key));
    }
    const actions = document.createElement('span');
    actions.className = 'fileListActionsHeading';
    header.append(name, columns, actions);
    cachedHeader = {header,sortKey,sortOrder};
    return header;
}

let byPath = new Map();
const folderRows = rowWindow(list, list, item => item.id, itemRow, '.itemName');
function render(reset = false, focus) {
    const query = search.value.trim().toLowerCase();
    visible = entries.filter(item => (hiddenFiles || !item.name.startsWith('.')) &&
        item.name.toLowerCase().includes(query) && matchesType(item)).sort(compareItems);
    const included = new Set(visible);
    for (const item of entries) if (!included.has(item)) item.checked = false;
    if (!visible.some(item => item.id === selectionAnchor)) selectionAnchor = undefined;
    const index = focus ? visible.findIndex(item => item.id === focus) : -1;
    folderRows.render(visible, listHeader(), reset, index);
    if (index >= 0) list.querySelector('[data-id="' + CSS.escape(focus) + '"] .itemName')?.focus({preventScroll:true});
    if (!visible.length) {
        const empty = document.createElement('p');
        empty.className = 'folderEmpty';
        empty.textContent = list.hasAttribute('data-loading') ? 'Loading more files…'
            : entries.length ? 'No matching items.' : 'This folder is empty.';
        list.append(empty);
    }
    syncSelection();
}

/** Reuse shared parent columns when the user moves along or between branches. */
async function prepareColumns(id, refresh = false) {
    if (view !== 'columns' || id === '/') return [];
    const path = [];
    for (let child = id; child !== '/'; child = parentOf(child)) path.unshift(child);
    const existing = new Map([...ancestors.children].map(column => [column.dataset.directory, column]));
    return Promise.all(path.map(async child => {
        const parent = parentOf(child);
        const previous = existing.get(parent);
        const column = previous ?? document.createElement('div');
        column.className = 'ancestorColumn';
        column.dataset.directory = parent;
        if (!previous) makeFolderDropTarget(column, () => column.dataset.directory);
        if (Number.isFinite(columnWidths[parent])) column.style.flexBasis = Math.max(120, Math.min(800, columnWidths[parent])) + 'px';
        const active = columnLists.get(previous)?.child;
        const hiddenBranchChanged = !hiddenFiles && active !== child &&
            [active, child].some(path => path?.split('/').at(-1).startsWith('.'));
        const reload = refresh instanceof Set ? refresh.has(parent) : refresh;
        if (previous && !reload && !previous.dataset.error && !hiddenBranchChanged) return {column,child};
        try {
            const {nodes} = await folderNodes(parent, refresh === true);
            const choices = nodes.filter(node => hiddenFiles || !node.text.startsWith('.') || node.id === child);
            choices.sort((a,b) => a.type.localeCompare(b.type) || nameCollator.compare(a.text,b.text));
            return {column,child,choices};
        } catch (error) {
            return {column,child,error:error.message};
        }
    }));
}

/** Keep every ancestor, including the workspace root, visible as a drop destination. */
export function renderFolderPath(id) {
    const heading = byId('folderName');
    heading.replaceChildren();
    heading.title = id;
    const root = control('Open root directory', FolderOpen, () => visit('/'));
    root.className = 'folderCrumb rootCrumb';
    root.dataset.directory = '/';
    if (id === '/') root.append(document.createTextNode('/'));
    makeFolderDropTarget(root, () => '/');
    heading.append(root);
    if (id === '/') return;
    let path = '';
    for (const [index, part] of id.split('/').entries()) {
        path = path ? path + '/' + part : part;
        const target = path;
        if (index) heading.append(document.createTextNode('/'));
        const crumb = document.createElement('button');
        crumb.type = 'button';
        crumb.className = 'folderCrumb';
        crumb.dataset.directory = target;
        crumb.title = target;
        crumb.setAttribute('aria-label', 'Open ' + target);
        crumb.textContent = part;
        crumb.onclick = () => visit(target);
        makeFolderDropTarget(crumb, () => target);
        heading.append(crumb);
    }
}

function columnHeader(parent) {
    const label = parent === '/' ? '/' : parent.split('/').at(-1);
    const header = control(parent === '/' ? 'Open root directory' : 'Open ' + parent, FolderOpen, () => visit(parent));
    header.className = 'ancestorHeader';
    header.dataset.directory = parent;
    const caption = document.createElement('span');
    caption.textContent = label;
    header.append(caption);
    makeFolderDropTarget(header, () => parent);
    return header;
}

function addColumnGrip(column) {
    const grip = document.createElement('div');
    grip.className = 'columnGrip resizeGrip';
    grip.tabIndex = 0;
    grip.setAttribute('role', 'separator');
    grip.setAttribute('aria-label', 'Resize folder column');
    grip.setAttribute('aria-orientation', 'vertical');
    const resize = width => {
        width = Math.round(Math.max(120, Math.min(800, width)));
        column.style.flexBasis = width + 'px';
        grip.setAttribute('aria-valuenow', String(width));
        columnWidths[column.dataset.directory] = width;
    };
    const save = () => { try { localStorage.setItem('folderColumnWidths', JSON.stringify(columnWidths)); } catch {} };
    grip.setAttribute('aria-valuemin', '120');
    grip.setAttribute('aria-valuemax', '800');
    grip.setAttribute('aria-valuenow', String(Math.round(column.getBoundingClientRect().width || 210)));
    grip.onpointerdown = event => {
        if (event.button !== 0) return;
        event.preventDefault();
        grip.setPointerCapture(event.pointerId);
        const start = event.clientX, width = column.getBoundingClientRect().width;
        const move = e => resize(width + e.clientX - start);
        const end = () => {
            grip.removeEventListener('pointermove', move);
            grip.removeEventListener('pointerup', end);
            grip.removeEventListener('pointercancel', end);
            save();
        };
        grip.addEventListener('pointermove', move);
        grip.addEventListener('pointerup', end, {once:true});
        grip.addEventListener('pointercancel', end, {once:true});
    };
    grip.onkeydown = event => {
        if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
        event.preventDefault();
        const width = column.getBoundingClientRect().width;
        resize(event.key === 'Home' ? 120 : event.key === 'End' ? 800 : width + (event.key === 'ArrowLeft' ? -10 : 10));
        save();
    };
    column.prepend(grip);
}

function columnButton(node, parent) {
    const folder = node.type !== 'file';
    const button = control(node.text, Folder, () => folder ? visit(node.id) : openNode({...node,parent}).catch(fail));
    button.dataset.pathId = node.id;
    makeFileDraggable(button, () => [node.id]);
    if (folder) makeFolderDropTarget(button, () => node.id);
    if (!folder) button.replaceChildren(fileIcon(node.id));
    const name = document.createElement('span');
    name.textContent = node.text;
    button.append(name);
    if (folder) button.append(createElement(ChevronRight));
    button.oncontextmenu = async event => {
        event.preventDefault();
        event.stopPropagation();
        const {clientX, clientY} = event;
        await visit(parent);
        if (directory !== parent) return;
        const item = visible.find(entry => entry.id === node.id);
        if (item) showContext(item, clientX, clientY);
    };
    return button;
}

const columnLists = new WeakMap();
function displayColumns(columns) {
    columns.forEach(({column, child, choices, error}, index) => {
        if (ancestors.children[index] !== column) ancestors.insertBefore(column, ancestors.children[index] ?? null);
        if (error) {
            column.dataset.error = 'true';
            column.textContent = error;
            columnLists.get(column)?.rows.dispose();
            columnLists.delete(column);
            return;
        }
        let state = columnLists.get(column);
        if (!state) {
            delete column.dataset.error;
            const parent = column.dataset.directory;
            const body = document.createElement('div');
            column.replaceChildren(columnHeader(parent), body);
            addColumnGrip(column);
            state = {rows:rowWindow(body, column, node => node.id, node => columnButton(node, parent),
                '[data-path-id]', (button, node) => {
                    if (node.id === state.child) button.setAttribute('aria-current', 'true');
                    else button.removeAttribute('aria-current');
                })};
            columnLists.set(column, state);
        }
        if (!choices && state.child === child) return;
        state.child = child;
        if (choices) state.choices = choices;
        const reveal = state.choices.findIndex(node => node.id === child);
        state.rows.render(state.choices, undefined, !!choices, reveal);
        const active = column.querySelector('[aria-current]');
        if (active && choices) {
            column.scrollTop = active.getBoundingClientRect().top - column.getBoundingClientRect().top
                + column.scrollTop - column.clientHeight / 2;
        }
    });
    while (ancestors.children.length > columns.length) {
        const column = ancestors.lastElementChild;
        columnLists.get(column)?.rows.dispose();
        column.remove();
    }
    if (columns.length) browser.scrollLeft = browser.scrollWidth;
}

async function renderColumns(refresh = false) {
    const version = ++columnVersion;
    const columns = await prepareColumns(directory, refresh);
    if (version === columnVersion) displayColumns(columns);
}

function updateItemDescriptions() {
    for (const row of list.querySelectorAll('.folderItem')) {
        const item = byPath.get(row.dataset.id);
        if (item) row.querySelector('.itemName').setAttribute('aria-description', itemDescription(item));
    }
}

function setView(mode) {
    view = mode;
    browser.dataset.view = mode;
    folderRows.measure();
    updateItemDescriptions();
    localStorage.setItem('folderView', mode);
    const button = byId('folderViewButton');
    button.replaceChildren(createElement(views[mode], {'aria-hidden':'true'}), createElement(ChevronDown, {'aria-hidden':'true'}));
    button.title = 'Change view (' + byId('view-' + mode).title + ')';
    button.setAttribute('aria-label', button.title);
    for (const key of Object.keys(views)) byId('view-' + key).setAttribute('aria-pressed', String(key === mode));
    renderColumns();
}

export function refreshFolderChanges(parents, changes, current) {
    if (!current() || (list.inert && !list.hasAttribute('data-loading'))) return;
    if (parents.has(directory) || [...parents].some(parent => parentOf(parent) === directory)) {
        return showFolder(directory, {current, refresh:true, parents, changes});
    }
    if (view === 'columns') return renderColumns(parents);
}

// Row listeners close over their original item. Retain that object only when
// every displayed field still matches the new authoritative snapshot.
function reconcileItems(items, changes) {
    const moved = new Map();
    const changed = new Set();
    for (const {from,to} of changes) {
        if (to) changed.add(to);
        if (from && to) moved.set(to, from);
        if (from && from === selectionAnchor) selectionAnchor = to;
    }
    return items.map(item => {
        const old = byPath.get(moved.get(item.id) ?? item.id);
        if (!old) return item;
        if (!changed.has(item.id) && old.folder === item.folder && old.thumbnail === item.thumbnail
            && old.metadata?.sizeByte === item.metadata?.sizeByte && old.metadata?.permission === item.metadata?.permission
            && old.metadata?.createdAt === item.metadata?.createdAt && old.metadata?.modifiedAt === item.metadata?.modifiedAt) return old;
        folderRows.invalidate(item.id);
        item.checked = old.checked;
        return item;
    });
}

export async function showFolder(id, {current = () => true, historyIndex, refresh = false, signal, opened, parents, changes} = {}) {
    const version = ++listing;
    const columnsVersion = ++columnVersion;
    const latest = () => version === listing && current();
    const changed = id !== directory;
    const incremental = changes && !changed && !list.hasAttribute('data-loading');
    const focused = incremental && document.activeElement.closest('.folderItem')?.dataset.id;
    const initial = !byId('right_panel').querySelector(':scope > :not([hidden])');
    if (initial) show('uploader', id);
    list.setAttribute('aria-busy','true');
    itemActions.forEach(element => { element.inert = true; });
    let finish;
    const timer = setTimeout(() => {
        if (latest() && initial && !list.childNodes.length) finish = showSkeleton(list,'Loading files',5);
    }, 220);
    let partial = false;
    // Present the first page once, then sort the complete snapshot once. Reuse the
    // same item objects so mounted rows, drag handlers and checked state stay in sync.
    function display({files, folders, info}, more) {
        if (!latest()) return;
        const scroll = list.scrollTop;
        const focus = partial ? document.activeElement.closest('.folderItem')?.dataset.id : focused;
        list.toggleAttribute('data-loading', more);
        folderInfo = info;
        folderDetails = (more ? 'Loading more…' + statusSeparator : '') + describeFolder(info);
        if (!partial && !incremental) {
            if (changed) { search.value = ''; selectionAnchor = undefined; typeFilter = 'all'; }
            recordLocation(id, 'default', historyIndex);
            directory = id;
            opened?.();
            show('uploader', folderDetails);
            renderFolderPath(id);
            if (changed) list.scrollTop = 0;
        }
        entries = [...folders,...files];
        if (partial) entries = entries.map(item => byPath.get(item.id) ?? item);
        if (incremental) entries = reconcileItems(entries, changes);
        byPath = new Map(entries.map(item => [item.id, item]));
        updateTypeOptions();
        render(!partial && !incremental, focus);
        if (incremental) list.scrollTop = scroll;
        partial = more;
        if (more) {
            clearTimeout(timer);
            finish?.();
            list.removeAttribute('aria-busy');
            list.inert = false;
        }
    }
    try {
        const [result, columns] = await Promise.all([
            folderListing(id, refresh, signal, refresh ? undefined : page => display(page, true)),
            prepareColumns(id, parents ?? refresh),
        ]);
        if (!latest()) return false;
        seedBranch(id, result);
        display(result, false);
        if (columnsVersion === columnVersion) displayColumns(columns);
        else renderColumns(parents ?? refresh);
        return true;
    } catch (error) {
        if (!latest()) return false;
        if (partial) {
            entries = visible = [];
            byPath.clear();
            folderRows.render([], undefined, true);
            folderInfo = undefined;
            folderDetails = 'Folder incomplete. Refresh to try again.';
            updateSelection();
            list.textContent = folderDetails;
        } else if (initial) list.textContent = 'Could not load this folder.';
        throw error;
    } finally {
        clearTimeout(timer);
        finish?.();
        if (version === listing) {
            list.removeAttribute('data-loading');
            list.removeAttribute('aria-busy');
            itemActions.forEach(element => { element.inert = false; });
            if (focused && latest() && document.activeElement === document.body) {
                const id = changes.find(change => change.from === focused)?.to ?? focused;
                list.querySelector('[data-id="' + CSS.escape(id) + '"] .itemName')?.focus({preventScroll:true});
            }
        }
    }
}

function refresh() {
    refreshTree();
    const panel = byId('uploader');
    if (!panel.hidden && !list.inert) showFolder(directory, {current:() => !panel.hidden, refresh:true}).catch(fail);
}
fileEvents.addEventListener('batchpublished', refresh);
fileEvents.addEventListener('batchrestored', refresh);

async function run(tasks, success) {
    let completed = 0;
    const changes = [];
    try {
        for (const [operation, data] of tasks) {
            changes.push(fileChange(operation, data, await mutate(operation, data)));
            completed++;
        }
        notify(success);
    } catch (error) {
        notify((completed ? completed + ' completed. ' : '') + error.message, true);
    } finally {
        if (completed === tasks.length) await refreshChanges(changes);
        else refresh();
    }
    return completed;
}

async function removeItems(items) {
    if (!items.length) return;
    const names = items.length === 1 ? items[0].name : items.length + ' selected items';
    if (await decide('Move ' + names + ' to private trash?', 'Move to trash')) {
        run(items.map(({id}) => ['delete_node',{id}]), 'Moved to trash.');
    }
}

function duplicate() {
    const [item] = selected();
    const parent = directory;
    const dot = item.folder ? -1 : item.name.lastIndexOf('.');
    const stem = dot > 0 ? item.name.slice(0,dot) : item.name;
    const ext = dot > 0 ? item.name.slice(dot) : '';
    const names = new Set(entries.map(file => file.name));
    let copy = stem + '-copy' + ext;
    for (let i = 2; names.has(copy); i++) copy = stem + '-copy-' + i + ext;
    askName('Duplicate ' + item.name, copy, text => run([['copy_node',{id:item.id,parent,text}]], 'Duplicated.'));
}

async function permissions() {
    const [item] = selected();
    const info = await request(routeUrl('files', {operation:'metadata', id:item.id}));
    askName('Permissions for ' + item.name + ' (octal)', info.permission.slice(-3), mode => {
        run([['permissions',{id:item.id, expected:info.permission, mode}]], 'Permissions updated.');
    }, folderMenuButton, 'Permissions (octal)');
}

export function startFolders(select, getDirectory) {
    openNode = select;
    currentDirectory = getDirectory;
    configureFileDrag(moves => {
        const relocated = moves.find(move => move.to && (directory === move.from || directory.startsWith(move.from + '/')));
        if (relocated && !byId('uploader').hidden) {
            const target = relocated.to + directory.slice(relocated.from.length);
            refreshTree();
            visit(target);
        } else refreshChanges(moves);
    }, () => setTimeout(showDragLayer, 0));
    makeFolderDropTarget(list, () => directory);
    // Keep off-screen ancestor columns reachable while a drag is in progress.
    let scrollDirection = 0, scrollFrame = 0, dragX = 0, dragY = 0;
    // A stable drag surface keeps the browser's native target valid while columns scroll.
    const dragLayer = document.createElement('div');
    dragLayer.id = 'folderDragLayer';
    dragLayer.hidden = true;
    document.body.append(dragLayer);
    const showDragLayer = () => {
        if (!isInternalFileDrag() || view !== 'columns' || byId('uploader').hidden) return;
        const rect = browser.getBoundingClientRect();
        Object.assign(dragLayer.style, {left:rect.left + 'px', top:rect.top + 'px', width:rect.width + 'px', height:rect.height + 'px'});
        dragLayer.hidden = false;
    };
    const stopScroll = () => {
        scrollDirection = 0;
        if (scrollFrame) cancelAnimationFrame(scrollFrame);
        scrollFrame = 0;
    };
    const scrollStep = () => {
        scrollFrame = 0;
        if (!scrollDirection || !isInternalFileDrag()) return;
        const before = browser.scrollLeft;
        browser.scrollLeft += scrollDirection * 12;
        if (browser.scrollLeft !== before) highlightFileDropAt(dragX, dragY, browser);
        if (browser.scrollLeft !== before) scrollFrame = requestAnimationFrame(scrollStep);
    };
    const scrollDuringDrag = event => {
        if (view !== 'columns' || !isInternalFileDrag()) { stopScroll(); return; }
        const rect = browser.getBoundingClientRect();
        dragX = event.clientX; dragY = event.clientY;
        const edge = Math.min(48, rect.width / 4);
        scrollDirection = event.clientX < rect.left + edge ? -1 : event.clientX > rect.right - edge ? 1 : 0;
        if (!scrollDirection) stopScroll();
        else if (!scrollFrame) scrollFrame = requestAnimationFrame(scrollStep);
        highlightFileDropAt(dragX, dragY, browser);
    };
    browser.addEventListener('dragover', scrollDuringDrag, true);
    dragLayer.addEventListener('dragover', scrollDuringDrag);
    document.addEventListener('dragover', event => {
        if (!isInternalFileDrag()) return;
        const rect = browser.getBoundingClientRect();
        const inside = event.clientX >= rect.left && event.clientX <= rect.right && event.clientY >= rect.top && event.clientY <= rect.bottom;
        if (!inside) { stopScroll(); return; }
        // Keep the native drop valid even if scrolling leaves WebKit's hit test behind.
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
    }, true);
    document.addEventListener('dragend', () => { stopScroll(); dragLayer.hidden = true; });
    document.addEventListener('drop', event => {
        stopScroll();
        if (retargetFileDrop(event, browser)) { dragLayer.hidden = true; event.stopImmediatePropagation(); }
    }, true);
    function add(group, id, label, icon, action) {
        const button = control(label, icon, action);
        button.id = id;
        byId(group).append(button);
        return button;
    }
    add('folderNav','folderBack','Back',ArrowLeft, () => browserHistory.back()).disabled = true;
    add('folderNav','folderForward','Forward',ArrowRight, () => browserHistory.forward()).disabled = true;
    const upTarget = () => parentOf(browserHistory.state?.workspace?.id || '/');
    const up = add('folderNav','folderUp','Up one level',ArrowUp, () => visit(upTarget()));
    up.disabled = true;
    makeFolderDropTarget(up, upTarget);
    const viewButton = add('folderViews', 'folderViewButton', 'Change view', views[view]);
    const viewMenu = byId('folderViewMenu');
    viewButton.setAttribute('popovertarget', viewMenu.id);
    viewMenu.addEventListener('beforetoggle', event => {
        if (event.newState === 'open') positionDropdown(viewMenu, viewButton, 150, 105);
    });
    for (const [name, icon] of Object.entries(views)) {
        const label = name === 'columns' ? 'Column view' : name === 'grid' ? 'Grid view' : 'List view';
        const option = add('folderViewMenu', 'view-' + name, label, icon, () => {
            setView(name);
            viewMenu.hidePopover();
            viewButton.focus();
        });
        option.append(label);
    }
    const multi = add('folderSelection','multiSelect','Select multiple',ListChecks, () => {
        multiSelect = !multiSelect;
        multi.setAttribute('aria-pressed', String(multiSelect));
        updateItemDescriptions();
    });
    multi.setAttribute('aria-pressed', 'false');
    add('folderCreateTools','newFile','New file',FilePlus2);
    add('folderCreateTools','folderCreate','New folder',FolderPlus, () => {
        const id = directory;
        askName('New folder','',text => run([['create_node',{id,type:'default',text}]],'Folder created.'));
    });
    add('folderTools','addFiles','Upload files',Upload, () => byId('upload').click());
    const tool = (id, label, icon, action) => {
        const button = add('folderItemActions', id, label, icon, action);
        button.append(label);
        return button;
    };
    tool('duplicateItem','Duplicate',Copy,duplicate);
    tool('renameItem','Rename',Pencil, () => {
        const [item] = selected();
        askName('Rename',item.name,text => run([['rename_node',{id:item.id,text}]],'Renamed.'));
    });
    tool('moveItems','Move to folder',FolderInput, () => {
        const items = selected();
        askName('Move to folder (/ for root)',directory, value => {
            const parent = value.replace(/^\/+|\/+$/g,'') || '/';
            run(items.map(({id}) => ['move_node',{id,parent}]),'Moved.');
        }, folderMenuButton, 'Workspace folder');
    });
    tool('permissions','Permissions',LockKeyhole, () => permissions().catch(fail));
    tool('compress','Create ZIP',FileArchive, () => {
        const names = selected().map(item => item.name);
        const folder = directory;
        askName('Create ZIP','archive.zip',text => run([['compress',{directory:folder,names:JSON.stringify(names),text}]],'ZIP created.'));
    });
    tool('extract','Extract',ArchiveRestore, () => run(selected().map(item => ['extract',{directory,id:item.name}]),'Extracted.'));
    tool('deleteSelected','Delete selected',Trash2, () => removeItems(selected())).className = 'danger';
    const sortFilter = add('folderViews', 'sortFilterButton', 'Sort and filter', SlidersHorizontal);
    sortFilter.setAttribute('popovertarget', 'folderSortFilter');
    const sortPanel = byId('folderSortFilter');
    const sortHelp = byId('folderSortHelp');
    sortHelp.onclick = () => sortHelp.setAttribute('aria-expanded', String(sortHelp.getAttribute('aria-expanded') !== 'true'));
    sortPanel.addEventListener('pointerdown', event => {
        if (!event.target.closest('.sortFilterHelp')) sortHelp.setAttribute('aria-expanded', 'false');
    });
    sortPanel.addEventListener('beforetoggle', event => {
        if (event.newState !== 'open') { sortHelp.setAttribute('aria-expanded', 'false'); return; }
        positionDropdown(sortPanel, sortFilter, 235, 240);
    });
    byId('folderSortKey').value = sortKey;
    byId('folderSortOrder').value = sortOrder;
    byId('folderSortKey').onchange = event => changeSort(event.target.value, sortOrder);
    byId('folderSortOrder').onchange = event => changeSort(sortKey, event.target.value);
    byId('folderTypeFilter').onchange = event => { typeFilter = event.target.value; updateTypeOptions(); render(); };
    updateTypeOptions();
    const hidden = byId('folderHidden');
    hidden.checked = hiddenFiles;
    hidden.onchange = () => writeLocalPreference('folderHidden', hidden.checked);
    window.addEventListener('storage', event => {
        if (event.key === 'folderView' && Object.hasOwn(views, event.newValue)) setView(event.newValue);
        if (event.key === 'folderHidden') {
            hiddenFiles = hidden.checked = event.newValue === 'true';
            render();
            renderColumns(true);
        }
    });
    const find = add('folderViews','folderFind','Search this folder',Search, () => {
        search.hidden = !search.hidden;
        find.setAttribute('aria-pressed',String(!search.hidden));
        if (search.hidden) { search.value = ''; render(); }
        else search.focus();
    });
    search.oninput = () => render();
    search.onkeydown = event => { if (event.key === 'Escape') find.click(); };
    all.append(createElement(SquareCheck, {'aria-hidden':'true'}));
    all.onclick = () => {
        const choose = !visible.length || !visible.every(item => item.checked);
        visible.forEach(item => { item.checked = choose; });
        selectionAnchor = choose ? visible[0]?.id : undefined;
        syncSelection();
    };
    const eventItem = event => byPath.get(event.target.closest('.folderItem')?.dataset.id);
    const nameOrBackground = target => target.closest('.itemName') || !target.closest('button, a, input, video, audio');
    list.onchange = event => {
        const file = eventItem(event);
        if (!file || !event.target.matches('.folderCheck')) return;
        file.checked = event.target.checked;
        selectionAnchor = file.id;
        syncSelection();
    };
    list.ondblclick = event => {
        const file = eventItem(event);
        if (file && nameOrBackground(event.target)) doubleClickItem(file, event);
    };
    list.onclick = event => {
        const file = eventItem(event);
        if (file && event.target.closest('.itemDelete')) return removeItems([file]);
        if (file && nameOrBackground(event.target)) return clickItem(file, event);
        if (event.target !== list) return;
        visible.forEach(item => { item.checked = false; });
        selectionAnchor = undefined;
        syncSelection();
    };
    list.oncontextmenu = event => {
        event.preventDefault();
        event.stopPropagation();
        showContext(eventItem(event) ?? null, event.clientX, event.clientY);
    };
    const breadcrumbs = byId('folderName');
    dismissContextMenu(contextMenu);
    breadcrumbs.oncontextmenu = event => {
        const crumb = event.target.closest('.folderCrumb');
        if (!crumb) return;
        event.preventDefault();
        showBreadcrumbContext(crumb, event.clientX, event.clientY);
    };
    breadcrumbs.onkeydown = event => {
        if (event.key !== 'ContextMenu' && !(event.shiftKey && event.key === 'F10')) return;
        const crumb = event.target.closest('.folderCrumb');
        if (!crumb) return;
        event.preventDefault();
        const {left, bottom} = crumb.getBoundingClientRect();
        showBreadcrumbContext(crumb, left, bottom);
    };
    list.addEventListener('keydown', event => {
        const file = eventItem(event);
        if (file && event.target.matches('.itemName')) {
            if (event.key === 'Enter') { event.preventDefault(); openItem(file); return; }
            if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
                event.preventDefault();
                const rect = event.target.getBoundingClientRect();
                showContext(file, rect.left, rect.bottom);
                return;
            }
        }
        if (!event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey) {
            if (event.key === 'Escape') {
                visible.forEach(item => { item.checked = false; });
                selectionAnchor = undefined;
                syncSelection();
            } else if (event.key === 'Delete' && selected().length) {
                event.preventDefault();
                removeItems(selected());
            } else if (event.key === 'F2' && selected().length === 1) {
                event.preventDefault();
                byId('renameItem').click();
            }
            return;
        }
        if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) return;
        if (event.key.toLowerCase() === 'a') { event.preventDefault(); if (all.getAttribute('aria-pressed') !== 'true') all.click(); }
        if (event.key.toLowerCase() === 'c' && selected().length) { event.preventDefault(); clipboard = {items:selected().slice(), cut:false}; }
        if (event.key.toLowerCase() === 'x' && selected().length) { event.preventDefault(); clipboard = {items:selected().slice(), cut:true}; }
        if (event.key.toLowerCase() === 'v' && clipboard?.items.length) { event.preventDefault(); pasteItems(); }
    });
    layoutToolbar();
    setView(view);
}

/** Keep the title bar to one row by moving the same controls into a menu. */
function positionDropdown(panel, button, width, height) {
    const rect = button.getBoundingClientRect();
    panel.style.top = Math.max(8, Math.min(rect.bottom + 4, innerHeight - height - 8)) + 'px';
    panel.style.left = Math.max(8, Math.min(rect.right - width, innerWidth - width - 8)) + 'px';
}

function layoutToolbar() {
    folderMenuButton.append(createElement(EllipsisVertical, {'aria-hidden':'true'}));
    const compact = matchMedia('(max-width: 1080px)');
    const narrow = matchMedia('(max-width: 760px)');
    const creation = byId('folderCreateTools'), upload = byId('addFiles');
    const selection = byId('folderSelection'), viewTools = byId('folderViews');
    function arrange() {
        if (folderMenu.matches(':popover-open')) folderMenu.hidePopover();
        if (narrow.matches) folderMenu.append(creation);
        else upload.before(creation);
        placeRefreshButton();
        if (compact.matches) folderMenu.append(selection);
        else viewTools.before(selection);
        folderMenu.append(byId('folderItemActions'));
        if (view === 'columns') browser.scrollLeft = browser.scrollWidth;
    }
    compact.addEventListener('change', arrange);
    narrow.addEventListener('change', arrange);
    folderMenu.addEventListener('beforetoggle', event => {
        if (event.newState !== 'open') return;
        const anchor = folderMenuButton.getBoundingClientRect();
        folderMenu.style.top = anchor.bottom + 4 + 'px';
        folderMenu.style.right = Math.max(8, innerWidth - anchor.right) + 'px';
    });
    folderMenu.addEventListener('click', event => {
        if (event.target.closest('button') && folderMenu.matches(':popover-open')) folderMenu.hidePopover();
    }, true);
    arrange();
}

const panel = byId('right_panel'), drop = byId('uploadDrop'), progress = byId('progress');
function destination() {
    const tab = byId('tabs').hidden ? null : byId('filesTab').querySelector('.active .open');
    return tab ? parentOf(tab.title) : currentDirectory();
}

function upload(files) {
    if (!files.length) return;
    if (!progress.hidden) return notify('Wait for the current upload to finish.', 'info');
    const form = new FormData();
    form.append('directory',destination());
    if (document.body.dataset.saveMode === 'review') form.append('stage','1');
    for (const file of files) form.append('files[]', file);
    const xhr = new XMLHttpRequest();
    xhr.open('POST',routeUrl('uploads'));
    xhr.setRequestHeader('X-CSRF-Token', csrf);
    xhr.responseType = 'json';
    progress.hidden = false;
    progress.value = 0;
    progress.style.width = panel.clientWidth + 'px';
    progress.style.top = panel.getBoundingClientRect().top + 'px';
    xhr.upload.onprogress = event => {
        if (event.lengthComputable) progress.value = 100 * event.loaded / event.total;
    };
    xhr.onloadend = () => {
        progress.hidden = true;
        if (xhr.response?.staged) {
            notify('Uploads staged for review.');
            openBatch();
            return;
        }
        if (Array.isArray(xhr.response?.files)) {
            notify('Upload complete.');
            refreshChanges(xhr.response.files.map(file => ({to:file.id})));
        } else {
            notify(xhr.response?.error || 'Upload failed.', true);
            refresh();
        }
    };
    xhr.send(form);
}
byId('upload').onchange = event => {
    upload(event.target.files);
    event.target.value = '';
};

// Capture external file drags before editors and embedded previews consume them.
function external(event) {
    return !isInternalFileDrag() && Array.from(event.dataTransfer?.types || []).includes('Files');
}
function showDrop(event) {
    if (!external(event)) return;
    event.preventDefault();
    const rect = panel.getBoundingClientRect();
    if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) {
        drop.hidden = true;
        return;
    }
    event.stopPropagation();
    event.dataTransfer.dropEffect = 'copy';
    if (drop.hidden) {
        Object.assign(drop.style,{left:rect.left+'px',top:rect.top+'px',width:rect.width+'px',height:rect.height+'px'});
        const folder = destination();
        drop.querySelector('span').textContent = 'Drop files to upload to ' + (folder === '/' ? 'Workspace' : folder);
        drop.hidden = false;
    }
}
document.addEventListener('dragenter',showDrop,true);
document.addEventListener('dragover',showDrop,true);
document.addEventListener('dragleave', event => {
    if (!event.relatedTarget && (event.target === drop || !event.clientX || !event.clientY)) drop.hidden = true;
}, true);
document.addEventListener('dragend', () => { drop.hidden = true; });
document.addEventListener('drop', event => {
    if (!external(event)) return;
    event.preventDefault();
    drop.hidden = true;
    if (panel.contains(event.target) || drop.contains(event.target)) {
        event.stopPropagation();
        upload(event.dataTransfer.files);
    }
},true);
