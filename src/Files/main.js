import { routeUrl, workspaceItemFromUrl } from '../Shared/routes.js';
/**
 * Connect the explorer to the text editor, upload panel and previews. A selection
 * counter prevents late responses from replacing the current view.
 */
import { showPanel, decide } from '../Shared/panels.js';
import { createIcons, FileDiff, FolderPlus, ChevronsUpDown, ChevronsDownUp, FilePlus2, FolderUp, LogOut, Ellipsis, FolderTree, GitBranch, Bookmark, History, Pencil, Columns2, Rows2, Keyboard, Minus, Maximize, X, Check, Info, ExternalLink, PanelLeft, Plus, RefreshCw, Search, Replace, Download, Image as ImageIcon, Settings, Server, Save, Trash2, ArchiveRestore, Sparkles, Terminal, UserRound, Link2 } from 'lucide';
import { startTree, refreshTree, revealFolder } from './tree';
import { byId, fail, fileEvents, metadata, placeRefreshButton, request, show } from '../Shared/api.js';
import { activateOpenTab, newTab, openEditor, refreshRestoredTab } from '../Editor/editor.js';
import { parentOf, recordLocation, showFolder, startFolders } from '../Uploads/uploads.js';
import { switchSidebar } from './sidebar.js';
import { preference } from '../Shared/preferences.js';
import { startSourceControl } from '../SourceControl/panel.js';
import { reviewFromUrl } from '../SourceControl/review-url.js';
import { startBookmarks } from '../Storage/bookmarks.js';
import { startConsole } from '../Terminal/console.js';
import { openOffice } from '../Documents/office.js';
import { showSkeleton } from '../Shared/loading.js';
import { mediaPreview } from './media-preview.js';
import { copyLinks, copyPathActions } from './clipboard.js';
import { closeProfile, startProfile } from '../Auth/profile.js';

let directory = '/';
let selection = 0;
let previewMetadata;
window.addEventListener('datetimechange', () => {
    if (!previewMetadata) return;
    const {info, prefix, panel} = previewMetadata;
    if (!byId(panel).hidden) byId('details').textContent = prefix + metadata(info);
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
    if (!toolFrame.hidden) {
        toolFrame.contentDocument?.getElementById('toggleExplorer')?.click();
        return;
    }
    explorer(sidebar.hidden);
    if (!mobile.matches) localStorage.setItem(sidebarKey,String(sidebar.hidden));
};
mobile.onchange = restoreSidebar;
byId('searchString').addEventListener('input', () => {
    if (mobile.matches || sidebar.hidden) explorer(true);
});
document.addEventListener('keydown', event => {
    if (mobile.matches && event.key === 'Escape' && !document.querySelector(':popover-open')) explorer(false);
    if (event.ctrlKey && event.shiftKey && event.code === 'KeyF' && preference('shortcuts.search','true') === 'true') {
        event.preventDefault();
        returnToWorkspace(() => { explorer(true); switchSidebar('sidebarExplorer'); byId('searchString').focus(); });
    }
    if (event.ctrlKey && event.shiftKey && event.code === 'KeyH' && preference('shortcuts.history','true') === 'true') {
        event.preventDefault(); openWorkspacePage(routeUrl('server', {view:'history'}));
    }
    if (event.ctrlKey && event.code === 'KeyB' && !event.target.closest('#console, .drawer, .inlinePanel')) {
        event.preventDefault();
        toggle.click();
    }
},true);
byId('right_panel').addEventListener('pointerdown', () => { if (mobile.matches) explorer(false); });

fileEvents.addEventListener('tabactivate', ({detail:{id, historyIndex, draft}}) => {
    selection++;
    directory = parentOf(id);
    recordLocation(id, 'file', historyIndex, draft);
    if (!draft) revealFolder(id, directory);
});
fileEvents.addEventListener('draftsaved', ({detail:{id}}) => recordLocation(id, 'file'));

async function select(node) {
    if (mobile.matches) explorer(false);
    const version = ++selection;
    const current = () => selection === version;
    if (node.type !== 'file') {
        if (await showFolder(node.id, {current, historyIndex:node.historyIndex})) {
            directory = node.id;
            revealFolder(node.id);
        }
        return;
    }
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
        data = await request(routeUrl('files', {operation:'get_content', id:node.id}));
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
    if (type === 'folder') {
        if (await showFolder(node.id, {current, historyIndex:node.historyIndex})) {
            directory = node.id;
            revealFolder(node.id);
        }
        return;
    }
    directory = node.parent;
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
        previewMetadata = {info, panel:'imageEditor', prefix:info.width + ' × ' + info.height + ' · '};
        show('imageEditor', info.width + ' × ' + info.height + ' · ' + details);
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
        previewMetadata = {info, panel:'docViewer', prefix:node.text + ' · ' + type.toUpperCase() + ' · '};
        show('docViewer', node.text + ' · ' + type.toUpperCase() + ' · ' + details);
        const download = document.createElement('a');
        download.href = routeUrl('download', {id:node.id});
        download.textContent = 'Download ' + node.text;
        download.download = node.text;
        const container = byId('docViewer');
        container.replaceChildren(download, document.createElement('hr'));
        if (['xlsx','xls','docx','doc'].includes(type)) {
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

createIcons({icons: {FileDiff, FolderPlus, ChevronsUpDown, ChevronsDownUp, FolderTree, GitBranch, Bookmark, History, Pencil, Columns2, Rows2, Keyboard, Minus, Maximize, X, Check, Info, ExternalLink, FilePlus2, FolderUp, LogOut, Ellipsis, PanelLeft, Plus, RefreshCw, Search, Replace, Download, Image:ImageIcon, Settings, Server, Save, Trash2, ArchiveRestore, Sparkles, Terminal, UserRound, Link2}});

function refreshPanel() {
    const version = selection;
    if (!byId('uploader').hidden) showFolder(directory, {
        current: () => selection === version && !byId('uploader').hidden,
        refresh: true,
    }).catch(fail);
}
byId('refreshHandler').onclick = () => {
    if (!toolFrame.hidden) {
        const refresh = toolFrame.contentDocument?.getElementById('refreshHandler');
        if (toolFrame.contentDocument?.getElementById('activity')) refresh?.click();
        else toolFrame.contentWindow.location.reload();
        return;
    }
    refreshTree();
    refreshPanel();
    if (!byId('sourcePanel').hidden) refreshSource();
};
startFolders(select, () => directory);
byId('new-tab').onclick = byId('newFile').onclick = () => newTab(directory);
const workspaceTools = byId('sidebarOverflow');
const workspaceMore = byId('sidebarMore');
const compactTools = matchMedia('(max-width: 760px)');
const movableTools = ['settingsHandler', 'sidebarServer', 'consoleButton'].map(byId);
function arrangeWorkspaceTools() {
    if (workspaceTools.matches(':popover-open')) workspaceTools.hidePopover();
    for (const tool of movableTools) (compactTools.matches ? workspaceTools : workspaceMore.parentElement).append(tool);
}
compactTools.addEventListener('change', arrangeWorkspaceTools);
workspaceTools.addEventListener('beforetoggle', event => {
    if (event.newState !== 'open') return;
    const rect = workspaceMore.getBoundingClientRect();
    workspaceTools.style.top = rect.bottom + 4 + 'px';
    workspaceTools.style.left = Math.max(4, Math.min(rect.left, innerWidth - 180)) + 'px';
});
workspaceTools.addEventListener('click', event => {
    if (event.target.closest('button, a')) workspaceTools.hidePopover();
});
arrangeWorkspaceTools();
byId('sidebarExplorer').onclick = () => switchSidebar('sidebarExplorer');
let toolFrame = byId('workspacePage');
const workspaceFiles = byId('workspaceFiles');
const workspacePageHeading = byId('workspacePageHeading');
let displayedWorkspace;
let afterTools;

function toolPage(url) {
    const target = new URL(url, location.href);
    const settings = new URL(routeUrl('settings'), location.href).pathname;
    return target.pathname === settings && !target.searchParams.has('route') ||
        target.pathname.startsWith(settings + '/') || target.searchParams.get('route') === 'settings'
        ? 'settings' : 'server';
}

function displayWorkspacePage(url) {
    const page = toolPage(url);
    document.body.dataset.toolPage = page;
    placeRefreshButton(false);
    for (const [id, name] of [['settingsHandler','settings'], ['sidebarServer','server']]) {
        if (page === name) byId(id).setAttribute('aria-current', 'page');
        else byId(id).removeAttribute('aria-current');
    }
    toggle.setAttribute('aria-controls', 'workspacePage');
    toggle.setAttribute('aria-expanded', 'true');
    workspaceFiles.hidden = true;
    toolFrame.hidden = false;
    toolFrame.title = page === 'settings' ? 'Settings' : 'Server';
    if (toolFrame.contentWindow.location.href !== url) {
        workspacePageHeading.textContent = toolFrame.title;
        toolFrame.contentWindow.location.replace(url);
    }
    workspacePageHeading.hidden = false;
}

function openWorkspacePage(url) {
    if (!workspaceInitialized) {
        workspaceReady.then(() => { if (workspaceInitialized) openWorkspacePage(url); });
        return;
    }
    url = new URL(url, location.href).href;
    if (history.state?.toolPage && location.href === url) return;
    const state = history.state;
    if (toolFrame.hidden) displayedWorkspace = state?.workspace;
    history[state?.toolPage ? 'replaceState' : 'pushState']({toolPage:true}, '', url);
    displayWorkspacePage(url);
}

function returnToWorkspace(action) {
    if (toolFrame.hidden) return action();
    if (afterTools) return;
    afterTools = action;
    history.back();
}

function hideWorkspacePage() {
    // Give each visit a fresh frame so its previous document cannot participate
    // in the workspace's history traversal.
    const nextFrame = toolFrame.cloneNode(false);
    nextFrame.hidden = true;
    toolFrame.replaceWith(nextFrame);
    toolFrame = nextFrame;
    toolFrame.addEventListener('load', connectWorkspacePage);
    workspaceFiles.hidden = false;
    workspacePageHeading.hidden = true;
    delete document.body.dataset.toolPage;
    placeRefreshButton();
    byId('settingsHandler').removeAttribute('aria-current');
    byId('sidebarServer').removeAttribute('aria-current');
    toggle.setAttribute('aria-controls', 'explorer');
    toggle.setAttribute('aria-expanded', String(!sidebar.hidden));
}

function connectWorkspacePage() {
    if (toolFrame.hidden) return;
    const contents = toolFrame.contentDocument;
    if (!contents?.body.dataset.page) {
        // Session expiry still uses the normal authentication page.
        if (contents?.querySelector('[name=signin]')) location.reload();
        return;
    }
    const heading = contents.getElementById('pageHeading');
    if (heading) workspacePageHeading.textContent = heading.textContent;
    const childToggle = contents.getElementById('toggleExplorer');
    childToggle.addEventListener('click', () => toggle.setAttribute('aria-expanded', childToggle.getAttribute('aria-expanded')));
    contents.addEventListener('click', event => {
        const link = event.target.closest('.systemNav a, .serverInfoSearch a');
        if (!link || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        openWorkspacePage(link.href);
    });
    contents.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches('.serverInfoSearch')) return;
        event.preventDefault();
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form));
        openWorkspacePage(url.href);
    });
}
toolFrame.addEventListener('load', connectWorkspacePage);
window.addEventListener('message', event => {
    if (event.origin !== location.origin || event.source !== toolFrame.contentWindow || toolFrame.hidden) return;
    const {type, node} = event.data ?? {};
    if (type === 'filemagician-open-path' && typeof node?.id === 'string') {
        returnToWorkspace(() => { switchSidebar('sidebarExplorer'); select(node).catch(fail); });
    }
});

for (const id of ['sidebarExplorer', 'sidebarSource', 'sidebarBookmarks', 'consoleButton']) {
    byId(id).addEventListener('click', event => {
        if (toolFrame.hidden) return;
        event.stopImmediatePropagation();
        returnToWorkspace(() => byId(id).click());
    }, true);
}
document.addEventListener('click', event => {
    const link = event.target.closest('[data-workspace-page]');
    if (!link || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    openWorkspacePage(link.href);
});
const logout = byId('logoutForm');
let confirmedLogout = false;
logout.onsubmit = async event => {
    if (confirmedLogout || !document.querySelector('.tab.unsaved, .officeDraft.dirty')) return;
    event.preventDefault();
    if (await decide('Discard unsaved edits and sign out?', 'Sign out', closeProfile())) {
        confirmedLogout = true;
        logout.requestSubmit();
    }
};
startProfile();
const refreshSource = startSourceControl(path => {
    refreshTree();
    refreshPanel();
    refreshRestoredTab(path).catch(fail);
}, path => select({id:path, type:'file', text:path.split('/').at(-1), parent:parentOf(path)}).catch(fail));
startBookmarks(select, switchSidebar);
startConsole(() => directory, select, refreshPanel);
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

let workspaceInitialized = false;
const workspaceReady = startTree(select, refreshPanel).then(() => {
    window.addEventListener('popstate', event => {
        if (event.state?.toolPage) {
            displayWorkspacePage(location.href);
            return;
        }
        if (!toolFrame.hidden) {
            hideWorkspacePage();
            const action = afterTools;
            afterTools = undefined;
            const review = reviewFromUrl();
            if (review) {
                refreshSource.restoreReview(review).then(() => action?.()).catch(fail);
                return;
            }
            if (event.state?.workspace?.id === displayedWorkspace?.id) {
                action?.();
                return;
            }
            restoreLocation(event.state?.workspace).then(() => action?.()).catch(fail);
            return;
        }
        const review = reviewFromUrl();
        if (review) { refreshSource.restoreReview(review); return; }
        restoreLocation(event.state?.workspace).catch(fail);
    });
    // A reload can reopen the published path even when the previous tab was a draft.
    const panel = new URLSearchParams(location.search).get('panel');
    const review = reviewFromUrl();
    return restoreLocation().then(async () => {
        const control = {source:'sidebarSource', bookmarks:'sidebarBookmarks', terminal:'consoleButton'};
        workspaceInitialized = true;
        if (review) { await refreshSource.restoreReview(review); return; }
        if (Object.hasOwn(control, panel)) byId(control[panel]).click();
    });
}).catch(fail);
