import { routeUrl, workspaceItemFromUrl, workspacePanelFromUrl } from '../../../Shared/Scripts/routes.js';
/**
 * Connect the explorer to the text editor, upload panel and previews. A selection
 * counter prevents late responses from replacing the current view.
 */
import { showPanel, hidePanel, decide } from '../../../Shared/Scripts/panels.js';
import { createIcons, FileClock, ChevronDown, TextSearch, ListChecks, FileDiff, FolderPlus, ChevronsUpDown, ChevronsDownUp, FilePlus2, FolderUp, LogOut, Ellipsis, FolderTree, GitBranch, Bookmark, History, Pencil, Columns2, Rows2, Keyboard, Minus, Maximize, X, Check, Info, ExternalLink, PanelLeft, Plus, RefreshCw, Search, Replace, Download, Image as ImageIcon, Settings, Server, Save, Trash2, ArchiveRestore, Sparkles, Terminal, UserRound, Link2 } from 'lucide';
import { startTree, refreshTree, revealFolder } from './tree.ts';
import { byId, fail, fileEvents, metadata, request, setStatusDetails, show, statusSeparator } from '../../../Shared/Scripts/api.js';
import { activateOpenTab, goToEditorLine, loadAce, newTab, openEditor, refreshRestoredTab } from '../../Editor/Scripts/editor.js';
import { parentOf, refreshFolderChanges, recordLocation, renderFolderPath, showFolder, startFolders } from '../../Uploads/Scripts/uploads.js';
import { switchSidebar } from './sidebar.js';
import { preference } from '../../../Shared/Scripts/preferences.js';
import { binding, matchesShortcut, shortcutLabel } from '../../../Shared/Scripts/keybindings.js';
import { reviewFromUrl } from '../../SourceControl/Scripts/review-url.js';
import { startBookmarks } from '../../Activity/Scripts/bookmarks.js';
import { startProjectNotes } from '../../Notes/Scripts/project-notes.js';
import { showSkeleton } from '../../../Shared/Scripts/loading.js';
import { mediaPreview } from './media-preview.js';
import { copyLinks, copyPathActions } from './clipboard.js';
import { closeProfile, startProfile } from '../../Auth/Scripts/profile.js';
import { startUpdates } from '../../../Shared/Scripts/updates.js';
import { startSettingsDrawer } from '../../../Shared/Scripts/systemView.js';
import { allowDiscardingDrafts } from '../../../Shared/Scripts/session.js';
import { lazyAction } from '../../../Shared/Scripts/lazyAction.js';

let directory = '/';
let selection = 0;
let navigation;
function advanceSelection() {
    navigation?.abort();
    navigation = new AbortController();
    return ++selection;
}
let previewMetadata;
window.addEventListener('datetimechange', () => {
    if (!previewMetadata) return;
    const {info, prefix, panel} = previewMetadata;
    if (!byId(panel).hidden) setStatusDetails(prefix + metadata(info));
});
let previewPath;
const previewToolbar = byId('previewToolbar');
const previewMenu = byId('previewMenu');
const previewMenuButton = byId('previewMenuButton');
previewMenu.querySelector('[data-copy-path]').replaceWith(copyPathActions(() => previewPath ? [previewPath] : []));

previewMenu.addEventListener('beforetoggle', event => {
    if (event.newState !== 'open') return;
    const anchor = previewMenuButton.getBoundingClientRect();
    previewMenu.style.top = anchor.bottom + 4 + 'px';
    previewMenu.style.right = Math.max(4, innerWidth - anchor.right) + 'px';
});
previewMenu.onclick = event => {
    const action = event.target.closest('[data-preview-copy]')?.dataset.previewCopy;
    if (!action || !previewPath || previewToolbar.hidden) return;
    previewMenu.hidePopover();
    copyLinks([previewPath]);
};
fileEvents.addEventListener('pathchange', ({detail:{from, to}}) => {
    if (!previewPath || (previewPath !== from && !previewPath.startsWith(from + '/'))) return;
    previewPath = to ? to + previewPath.slice(from.length) : undefined;
    previewMenuButton.hidden = !previewPath;
    if (!previewPath) previewMenu.hidePopover();
});

const mobile = matchMedia('(max-width: 720px)');
const toggle = byId('toggleExplorer');
function updateShortcutTitles() {
    const keys = binding('explorer');
    toggle.title = 'Toggle explorer' + (keys ? ' (' + shortcutLabel(keys) + ')' : '');
}
updateShortcutTitles();
window.addEventListener('storage', event => { if (event.key === 'fileMagician.keybindings' || event.key === null) updateShortcutTitles(); });
const sidebar = byId('explorer');
const sidebarKey = 'fileMagician.hideExplorer';
function explorer(open) {
    sidebar.hidden = !open;
    sidebar.classList.toggle('visible',open);
    toggle.setAttribute('aria-expanded',String(open));
}
function restoreSidebar() {
    explorer(!mobile.matches && localStorage.getItem(sidebarKey) !== 'true');
}
restoreSidebar();
toggle.onclick = () => {
    explorer(sidebar.hidden);
    if (!mobile.matches) localStorage.setItem(sidebarKey,String(sidebar.hidden));
};
mobile.onchange = restoreSidebar;
byId('searchString').addEventListener('input', () => {
    if (mobile.matches || sidebar.hidden) explorer(true);
});
function workspaceShortcut(event) {
    if (byId('shortcutSettings')?.dataset.recording === 'true') return;
    if (mobile.matches && event.key === 'Escape' && !document.querySelector(':popover-open')) explorer(false);
    if (event.target.closest('.tabRename, .drawer, .inlinePanel')) return;
    if (matchesShortcut(event, 'terminal')) {
        event.preventDefault(); event.stopImmediatePropagation();
        byId('consoleButton').click();
    } else if (event.target.closest('#console')) return;
    else if (matchesShortcut(event, 'search')) {
        event.preventDefault(); event.stopImmediatePropagation();
        hidePanel(settingsDrawer);
        explorer(true); switchSidebar('sidebarExplorer'); byId('searchString').focus();
    } else if (matchesShortcut(event, 'history')) {
        event.preventDefault(); event.stopImmediatePropagation(); window.open(routeUrl('server', {view:'history'}), '_blank', 'noopener');
    } else if (matchesShortcut(event, 'explorer')) {
        event.preventDefault(); event.stopImmediatePropagation();
        toggle.click();
    }
}
document.addEventListener('keydown', workspaceShortcut, true);
byId('right_panel').addEventListener('pointerdown', () => { if (mobile.matches) explorer(false); });

fileEvents.addEventListener('tabactivate', ({detail:{id, historyIndex, draft}}) => {
    advanceSelection();
    directory = parentOf(id);
    renderFolderPath(directory);
    recordLocation(id, 'file', historyIndex, draft);
    if (!draft) revealFolder(id, directory);
});
fileEvents.addEventListener('draftsaved', ({detail:{id}}) => recordLocation(id, 'file'));

async function select(node) {
    if (mobile.matches) explorer(false);
    const version = advanceSelection();
    const {signal} = navigation;
    const current = () => selection === version;
    const folder = async () => {
        const opened = () => { directory = node.id; };
        if (await showFolder(node.id, {current, signal, opened, historyIndex:node.historyIndex})) revealFolder(node.id);
    };
    if (node.type !== 'file') return folder();
    if (node.historyIndex !== undefined && activateOpenTab(node.id, node.historyIndex)) return;
    const pending = byId('fileLoading');
    let finish;
    const timer = setTimeout(() => {
        if (!current() || byId('right_panel').querySelector(':scope > :not([hidden])')) return;
        finish = showSkeleton(pending, 'Loading ' + node.text);
        show('fileLoading', node.text);
    }, 140);
    let data;
    try {
        data = await request(routeUrl('files', {operation:'get_content', id:node.id}), null, {signal});
        if (current() && data.editable) await loadAce();
    } catch (error) {
        if (!current()) return;
        if (finish) pending.textContent = 'Could not open this file.';
        throw error;
    } finally {
        clearTimeout(timer);
        finish?.();
    }
    if (!current()) return;
    const { type, content, info } = data;
    if (type === 'folder') return folder();
    directory = node.parent;
    renderFolderPath(directory);
    const details = metadata(info);
    if (data.editable) {
        return openEditor(node.id, content, details, false, info.revision, node.historyIndex, info);
    }
    recordLocation(node.id, 'file', node.historyIndex);
    revealFolder(node.id, directory);
    previewPath = node.id;
    previewMenuButton.hidden = false;
    byId('previewName').title = byId('previewName').textContent = node.text;
    const format = info.mime ? info.width + ' × ' + info.height : type.toUpperCase();
    byId('previewDetails').textContent = format ? format + ' · ' + info.size : info.size;
    if (info.mime) {
        previewMetadata = {info, panel:'imageEditor', prefix:info.width + ' × ' + info.height + statusSeparator};
        show('imageEditor', info.width + ' × ' + info.height + statusSeparator + details);
        const image = byId('imageEditor').querySelector('img');
        image.width = info.width;
        image.height = info.height;
        image.alt = node.text;
        const src = content + '&v=' + encodeURIComponent(info.revision);
        if (image.getAttribute('src') !== src) image.src = src;
        byId('downloadImage').href = routeUrl('download', {id:node.id});
        byId('downloadImage').download = node.text;
        byId('editImage').href = routeUrl('image', {image:node.id});
        image.classList.remove('actualSize');
        byId('imageZoom').textContent = 'Fit';
        byId('imageZoom').title = 'Show image at actual size';
        byId('imageZoom').setAttribute('aria-label', byId('imageZoom').title);
    } else {
        previewMetadata = {info, panel:'docViewer', prefix:node.text + statusSeparator + type.toUpperCase() + statusSeparator};
        show('docViewer', node.text + statusSeparator + type.toUpperCase() + statusSeparator + details);
        const download = document.createElement('a');
        download.href = routeUrl('download', {id:node.id});
        download.textContent = 'Download ' + node.text;
        download.download = node.text;
        const container = byId('docViewer');
        container.replaceChildren(download, document.createElement('hr'));
        if (['xlsx','xls','docx','doc'].includes(type)) {
            const {openOffice} = await import('../../Documents/Scripts/office.js');
            if (!current()) return;
            return openOffice(container, node.id, node.parent, info.sizeByte, download.href);
        }
        if (type === 'pdf') {
            const preview = document.createElement('iframe');
            preview.loading = 'lazy';
            preview.title = node.text;
            preview.src = content;
            container.append(preview);
        } else if (['mp3','wav','ogg','mp4','webm'].includes(type)) {
            const tag = ['mp4','webm'].includes(type) ? 'video' : 'audio';
            container.append(mediaPreview(tag, content, node.text));
        }
    }
}

byId('imageZoom').onclick = () => {
    const actual = byId('imageEditor').querySelector('img').classList.toggle('actualSize');
    const control = byId('imageZoom');
    control.textContent = actual ? '100%' : 'Fit';
    control.title = actual ? 'Fit image to view' : 'Show image at actual size';
    control.setAttribute('aria-label', control.title);
};

createIcons({icons: {FileClock, ChevronDown, TextSearch, ListChecks, FileDiff, FolderPlus, ChevronsUpDown, ChevronsDownUp, FolderTree, GitBranch, Bookmark, History, Pencil, Columns2, Rows2, Keyboard, Minus, Maximize, X, Check, Info, ExternalLink, FilePlus2, FolderUp, LogOut, Ellipsis, PanelLeft, Plus, RefreshCw, Search, Replace, Download, Image:ImageIcon, Settings, Server, Save, Trash2, ArchiveRestore, Sparkles, Terminal, UserRound, Link2}});

function refreshPanel() {
    const version = selection;
    if (!byId('uploader').hidden) showFolder(directory, {
        current: () => selection === version && !byId('uploader').hidden,
        refresh: true,
    }).catch(fail);
}
byId('refreshHandler').onclick = () => {
    refreshTree();
    refreshPanel();
    if (!byId('sourcePanel').hidden) sourceControl().then(refresh => refresh()).catch(fail);
};
startFolders(select, () => directory);
lazyAction('workspaceSearch', async () => (await import('./workspace-search.js')).startWorkspaceSearch(async item => {
    try {
        await select({id:item.id, type:'file', text:item.id.split('/').at(-1), parent:parentOf(item.id)});
        goToEditorLine(item.id,item.line);
    } catch (error) { fail(error); }
}));
lazyAction('workspaceBackup', async () => (await import('./workspace-backup.js')).startWorkspaceBackup());
document.addEventListener('keydown',event => {
    if (event.defaultPrevented || event.altKey || event.shiftKey || !(event.metaKey || event.ctrlKey) || event.code !== 'KeyP'
        || event.target.closest('.drawer,[role="dialog"],:popover-open')) return;
    event.preventDefault();
    byId('workspaceSearch').click();
});
byId('new-tab').onclick = byId('newFile').onclick = async () => {
    const version = advanceSelection();
    try {
        await loadAce();
        if (selection === version) newTab(directory);
    } catch (error) {
        if (selection === version) fail(error);
    }
};
byId('sidebarExplorer').onclick = () => switchSidebar('sidebarExplorer');
byId('sidebarWorkspace').onclick = () => switchSidebar('sidebarExplorer');
const settingsDrawer = startSettingsDrawer();
let restoringPanel = false;
for (const id of ['sidebarWorkspace', 'sidebarExplorer', 'sidebarSource', 'sidebarBookmarks', 'sidebarNotes', 'consoleButton']) {
    byId(id)?.addEventListener('click', () => {
        if (!restoringPanel) hidePanel(settingsDrawer);
    }, true);
}
const logout = byId('logoutForm');
let confirmedLogout = false;
logout.onsubmit = async event => {
    if (confirmedLogout || !document.querySelector('.tab.unsaved, .officeDraft.dirty, #notesPanel[data-unsaved]')) return;
    event.preventDefault();
    if (await decide('Discard unsaved edits and sign out?', 'Sign out', closeProfile())) {
        confirmedLogout = true;
        allowDiscardingDrafts();
        logout.requestSubmit();
    }
};
startProfile();
startUpdates();
let source;
function sourceControl() {
    return source ??= import('../../SourceControl/Scripts/panel.js').then(({startSourceControl}) =>
        startSourceControl(path => {
            refreshTree();
            refreshPanel();
            refreshRestoredTab(path).catch(fail);
        }, path => select({id:path, type:'file', text:path.split('/').at(-1), parent:parentOf(path)}).catch(fail))
    ).catch(error => { source = undefined; throw error; });
}
byId('sidebarSource').onclick = async () => {
    const panel = byId('sourcePanel');
    switchSidebar('sidebarSource');
    if (panel.inert) return;
    panel.inert = true;
    try {
        const refresh = await sourceControl();
        if (!panel.hidden) refresh.open();
    } catch (error) { fail(error); }
    finally { panel.inert = false; }
};
startBookmarks(select, switchSidebar);
startProjectNotes();
lazyAction('consoleButton', async () => (await import('../../Terminal/Scripts/console.js'))
    .startConsole(() => directory, select, refreshPanel));
byId('consoleButton').addEventListener('click', () => { if (mobile.matches) explorer(false); });
function restoreLocation(entry) {
    const id = entry?.id ?? (workspaceItemFromUrl() || '/');
    const type = entry?.type ?? (id === '/' ? 'default' : 'file');
    const historyIndex = entry?.index ?? 0;
    return select({id, type, text:id.split('/').at(-1) || 'Workspace', parent:parentOf(id), historyIndex}).catch(error => {
        fail(error);
        if (id !== '/') return select({id:'/', type:'default', historyIndex});
    });
}

// recordLocation normalizes the URL as soon as the first folder opens.
const initialReview = reviewFromUrl();
const initialPanel = workspacePanelFromUrl();
const treeReady = startTree(select, (parents, changes) => {
    if (!parents) return refreshPanel();
    const version = selection;
    return refreshFolderChanges(parents, changes, () => version === selection && !byId('uploader').hidden);
});
const initialLocation = workspaceItemFromUrl() ? treeReady.then(() => restoreLocation()) : restoreLocation();
Promise.all([treeReady, initialLocation]).then(async () => {
    window.addEventListener('popstate', event => {
        const review = reviewFromUrl();
        if (review) { sourceControl().then(refresh => refresh.restoreReview(review)).catch(fail); return; }
        restoreLocation(event.state?.workspace).catch(fail);
    });
    try {
        if (sessionStorage.getItem('fm-job:' + routeUrl('files',{operation:'job_status'}))) {
            const { resumeJob } = await import('../../../Shared/Scripts/workspaceJobs.js');
            const job = await resumeJob();
            if (job) {
                refreshTree();
                refreshPanel();
                if (job.kind === 'backup') {
                    const { downloadBackup } = await import('./workspace-backup.js');
                    await downloadBackup(job.id);
                }
            }
        }
    } catch (error) { fail(error); }
    // A reload can reopen the published path even when the previous tab was a draft.
    const control = {source:'sidebarSource', bookmarks:'sidebarBookmarks', terminal:'consoleButton'};
    if (initialReview) { await (await sourceControl()).restoreReview(initialReview); return; }
    if (Object.hasOwn(control, initialPanel)) {
        // Restoring a panel beneath the settings drawer should leave the drawer open.
        restoringPanel = true;
        try { byId(control[initialPanel]).click(); }
        finally { restoringPanel = false; }
    }
}).catch(fail);
