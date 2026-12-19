import { assetUrl, routeUrl } from '../Shared/js/routes.js';
/**
 * Manage Ace tabs, preferences and save shortcuts. Each open tab tracks its path,
 * revision and unsaved edits across explorer moves and renames.
 */
import { createElement, X, Eye, CodeXml, Table2 } from 'lucide';
import { decide } from '../Shared/js/panels.js';
import { showDiff } from '../SourceControl/split.js';
import { askName, hasNode, refreshTree } from '../Files/tree';
import { copyLinks, copyPathActions } from '../Files/clipboard.js';
import { byId, fail, fileEvents, metadata, notify, request, show } from '../Shared/js/api.js';
import { languages, snippets } from './languages.js';
import { preview } from '../Documents/preview.js';
import { preference } from '../Shared/js/preferences.js';
import { editorPreferences } from './editor-preferences.js';
import { binding, shortcutAction, shortcutLabel } from '../Shared/js/keybindings.js';
import { dismissContextMenu } from '../Shared/js/overlay-motion.js';

const modes = new Map();
let ace;
let aceLoading;

export function loadAce() {
    if (aceLoading) return aceLoading;
    const script = document.createElement('script');
    script.src = assetUrl('js/ace.js');
    aceLoading = new Promise((resolve, reject) => {
        script.onload = resolve;
        script.onerror = () => reject(new Error('Could not load the code editor. Try opening the file again.'));
        document.head.append(script);
    }).then(() => {
        const runtime = window.ace;
        if (!runtime) throw new Error('Could not start the code editor.');
        // Use the same versioned directory for language packs and validation workers.
        const basePath = new URL('.', script.src).href.replace(/\/$/, '');
        runtime.config.set('basePath', basePath);
        runtime.config.set('workerPath', basePath);
        for (const [group, entries] of Object.entries(languages)) {
            const url = basePath + '/ace-' + group + '.js';
            for (const [mode, extensions] of Object.entries(entries)) {
                runtime.config.setModuleUrl('ace/mode/' + mode, url);
                if (snippets.includes(mode)) runtime.config.setModuleUrl('ace/snippets/' + mode, url);
                for (const extension of extensions) modes.set(extension, 'ace/mode/' + mode);
            }
        }
        ace = runtime;
    }).catch(error => {
        script.remove();
        aceLoading = undefined;
        throw error;
    });
    return aceLoading;
}

const tabs = new Map();
let settings;
let active;
let counter = 0;
let renderTimer;
const panel = byId('livePreview');
const toggle = byId('togglePreview');

function renderPreview() {
    clearTimeout(renderTimer);
    panel.inert = false;
    const tab = active?.kind === 'diff' ? null : active;
    const visual = byId('visualEdit');
    visual.hidden = !tab || tab.isNew || !/\.(svg|fm\.json)$/i.test(tab.id);
    if (!visual.hidden) visual.href = routeUrl('image', {image:tab.id});
    toggle.hidden = !tab || !['md','csv','json'].includes(tab.extension);
    panel.hidden = toggle.hidden || !!tab?.sourceOnly;
    const grid = tab?.extension === 'csv';
    toggle.title = panel.hidden ? (grid ? 'Show grid' : 'Preview') : 'Source only';
    toggle.setAttribute('aria-label', toggle.title);
    toggle.replaceChildren(createElement(panel.hidden ? (grid ? Table2 : Eye) : CodeXml, {'aria-hidden':'true'}));
    toggle.setAttribute('aria-expanded', String(!panel.hidden));
    tab?.editor.resize();
    if (panel.hidden) return;
    try {
        preview(panel, tab.extension, tab.editor.getValue(), value => {
            if (active !== tab) return;
            const session = tab.editor.session;
            const last = session.getLength() - 1;
            const Range = ace.require('ace/range').Range;
            tab.fromGrid = true;
            try { session.replace(new Range(0, 0, last, session.getLine(last).length), value); }
            finally { tab.fromGrid = false; }
        });
    } catch {
        panel.textContent = 'Cannot preview this file. You can still edit its source.';
    }
}

toggle.onclick = () => {
    active.sourceOnly = !active.sourceOnly;
    renderPreview();
};
const languageControl = byId('editorLanguage');
for (const name of ['text', ...Object.values(languages).flatMap(group => Object.keys(group))]) {
    languageControl.add(new Option(name === 'text' ? 'Plain text' : name.replace('_', '/'), name));
}
languageControl.onchange = () => { const tab = menuTab || active; if (tab) { tab.editor.session.setMode('ace/mode/' + languageControl.value); cursor(tab); } };
byId('editorLineEndings').onchange = event => {
    const tab = menuTab || active;
    if (!tab) return;
    const session = tab.editor.session, before = session.getValue();
    session.setNewLineMode(event.target.value);
    if (session.getValue() !== before) tab.item.classList.add('unsaved');
    cursor(tab);
};
byId('saveTab').onclick = () => { if (active) save(active); };
byId('findTab').onclick = () => active?.editor.execCommand('find');
byId('replaceTab').onclick = () => active?.editor.execCommand('replace');
function shortcutTitles() {
    for (const [id, label, action] of [['saveTab','Save file','save'], ['findTab','Find','find'], ['replaceTab','Find and replace','editorReplace']]) {
        const keys = binding(action);
        byId(id).title = label + (keys ? ' (' + shortcutLabel(keys) + ')' : '');
    }
}
shortcutTitles();
window.addEventListener('storage', event => { if (event.key === 'fileMagician.keybindings' || event.key === null) shortcutTitles(); });
document.addEventListener('keydown', event => {
    if (!active || byId('tabs').hidden || !event.target.closest('.editor, #livePreview, .tabbar, .sourceDiffView')) return;
    const navigate = step => {
        const ordered = [...byId('filesTab').children].map(item => item._tab);
        const index = ordered.indexOf(active);
        if (index >= 0 && ordered.length > 1) activate(ordered[(index + step + ordered.length) % ordered.length]);
    };
    const actions = {
        save:() => save(active),
        find:() => active.editor.execCommand('find'),
        editorReplace:() => active.editor.execCommand('replace'),
        editorFindNext:() => active.editor.execCommand('findnext'),
        editorFindPrevious:() => active.editor.execCommand('findprevious'),
        editorGoToLine:() => active.editor.execCommand('gotoline'),
        editorComment:() => active.editor.execCommand('togglecomment'),
        editorUndo:() => active.editor.execCommand('undo'),
        editorRedo:() => active.editor.execCommand('redo'),
        editorSaveAll:async () => { for (const tab of tabs.values()) if (tab.editor && tab.item.classList.contains('unsaved')) await save(tab); },
        editorNew:() => byId('new-tab').click(),
        editorClose:() => close(active),
        editorNext:() => navigate(1),
        editorPrevious:() => navigate(-1),
        editorPreview:() => { if (!toggle.hidden) toggle.click(); },
        settings:() => byId('settingsHandler').click(),
    };
    const tabActions = ['editorSaveAll', 'editorNew', 'editorClose', 'editorNext', 'editorPrevious', 'settings'];
    const typingPreview = !!event.target.closest('#livePreview input, #livePreview textarea, #livePreview [contenteditable]:not([contenteditable="false"])');
    const eligible = Object.keys(actions).filter(key => (active.editor || tabActions.includes(key)) &&
        (!typingPreview || !['editorUndo', 'editorRedo', 'editorComment'].includes(key)));
    const id = shortcutAction(event, eligible);
    if (!id) {
        // Ace's search box has its own hard-coded shortcuts, separate from the
        // editor command bindings. Let browser defaults run after a remap.
        if (event.target.closest('.ace_search') && (event.ctrlKey || event.metaKey) &&
            !event.getModifierState('AltGraph') &&
            ((!event.shiftKey && !event.altKey && ['KeyF', 'KeyH', 'KeyG'].includes(event.code)) ||
             (event.metaKey && event.altKey && !event.shiftKey && event.code === 'KeyF') ||
             (!event.altKey && event.shiftKey && event.code === 'KeyG'))) event.stopPropagation();
        return;
    }
    event.preventDefault(); event.stopImmediatePropagation(); actions[id]();
}, true);

function apply(editor) {
    const theme = settings.theme === 'auto' ? (document.documentElement.dataset.mode === 'dark' ? 'monokai' : 'eclipse') : settings.theme;
    editor.setOptions({
        theme: 'ace/theme/' + theme, fontSize: settings.font_size,
        wrap: settings.wrap_text, useSoftTabs: settings.soft_tab, tabSize: settings.soft_tab_size,
        showInvisibles: settings.show_invisible, showGutter: settings.show_gutter,
        displayIndentGuides: settings.show_indent, showPrintMargin: false,
        enableSnippets: true, enableBasicAutocompletion: true
    });
}

function loadEditorSettings() {
    settings = editorPreferences(JSON.parse(document.body.dataset.editorPreferences || 'null'));
}
loadEditorSettings();
window.addEventListener('storage', event => {
    if (event.key && !event.key.startsWith('editor.')) return;
    // Merge the changed preference without discarding the other server values.
    const saved = JSON.parse(document.body.dataset.editorPreferences || 'null') || {};
    if (event.key) {
        const name = event.key.slice('editor.'.length);
        if (event.newValue === null) delete saved[name];
        else saved[name] = event.newValue;
    } else for (const key of Object.keys(saved)) delete saved[key];
    document.body.dataset.editorPreferences = JSON.stringify(saved);
    loadEditorSettings();
    for (const tab of tabs.values()) if (tab.editor) apply(tab.editor);
    if (active) cursor(active);
});

window.addEventListener('appearancechange', () => {
    if (settings.theme === 'auto') for (const tab of tabs.values()) if (tab.editor) apply(tab.editor);
});
window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    settings = editorPreferences(JSON.parse(document.body.dataset.editorPreferences || 'null'), true);
    for (const tab of tabs.values()) if (tab.editor) apply(tab.editor);
    if (active) cursor(active);
});

window.addEventListener('datetimechange', () => {
    for (const tab of tabs.values()) if (tab.info) tab.details = metadata(tab.info);
    if (active && !byId('tabs').hidden) byId('details').textContent = active.details;
});

export function activateOpenTab(id, historyIndex) {
    if (!tabs.has(id)) return false;
    activate(tabs.get(id), historyIndex);
    return true;
}

function activate(tab, historyIndex) {
    active = tab;
    show('tabs', tab.details);
    fileEvents.dispatchEvent(new CustomEvent('activecomparison', {detail:{id:tab.kind === 'diff' ? tab.id : null, review:tab.kind === 'diff' ? tab.review : null}}));
    if (tab.kind !== 'diff') fileEvents.dispatchEvent(new CustomEvent('tabactivate', {detail:{id:tab.id, historyIndex, draft:tab.isNew}}));
    for (const other of tabs.values()) {
        other.item.classList.toggle('active', other === tab);
        (other.pane || other.editor.container).hidden = other !== tab;
    }
    renderPreview();
    for (const id of ['findTab', 'replaceTab', 'saveTab']) byId(id).disabled = tab.kind === 'diff';
    if (tab.kind === 'diff') { byId('line').textContent = 'Read-only comparison'; tab.pane.focus({preventScroll:true}); }
    else tab.editor.focus();
    tab.item.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    if (tab.kind !== 'diff') cursor(tab);
}

function cursor(tab) {
    if (!tab?.editor || active !== tab || byId('tabs').hidden) return;
    const {row, column} = tab.editor.getCursorPosition();
    const session = tab.editor.session;
    const range = tab.editor.getSelectionRange();
    const length = [...session.getTextRange(range)].length;
    byId('line').textContent = 'Ln ' + (row + 1) + ', Col ' + (column + 1) + (length ? ' · ' + length + ' selected' : '');
    const status = tab.saving ? 'Saving…' : tab.item.classList.contains('unsaved') ? 'Unsaved' : 'Saved';
    const mode = session.getMode().$id.replace('ace/mode/', '');
    const ending = session.getDocument().getNewLineCharacter() === '\r\n' ? 'windows' : 'unix';
    byId('line').textContent += ' · ' + status + ' · ' + (mode === 'text' ? 'Plain text' : mode.replace('_', '/')) +
        ' · ' + (session.getUseSoftTabs() ? 'Spaces: ' : 'Tab size: ') + session.getTabSize() +
        ' · UTF-8 · ' + (ending === 'windows' ? 'CRLF' : 'LF');
    byId('editorLanguage').value = mode;
    byId('editorLineEndings').value = ending;
}

function encode(text) {
    const bytes = new TextEncoder().encode(text);
    let binary = '';
    for (let i = 0; i < bytes.length; i += 8192) {
        binary += String.fromCharCode(...bytes.subarray(i, i + 8192));
    }
    return btoa(binary);
}

async function save(tab) {
    if (tab.saving) return;
    tab.saving = true;
    cursor(tab);
    const text = tab.editor.getValue();
    try {
        const result = await request(routeUrl('files', {operation:'save_content'}), {
            id: tab.id, newfile: tab.isNew ? 1 : 0, content: encode(text), revision: tab.revision
        });
        tab.revision = result.revision;
        if (tab.isNew) refreshTree();
        const created = tab.isNew;
        tab.isNew = false;
        if (created && tab === active && !byId('tabs').hidden) {
            renderPreview();
            fileEvents.dispatchEvent(new CustomEvent('draftsaved', {detail:{id:tab.id}}));
        }
        // Edits made while the save was in flight still need their own save.
        if (tabs.get(tab.id) === tab && tab.editor.getValue() === text) tab.item.classList.remove('unsaved');
        notify('File saved.');
    } catch (error) { fail(error); }
    finally { tab.saving = false; cursor(tab); }
}

async function close(tab) {
    if (tab.item.classList.contains('unsaved') && !await decide('Discard changes to ' + tab.id + '?', 'Discard', tab.item)) return false;
    tabs.delete(tab.key || tab.id);
    if (tab.isNew) fileEvents.dispatchEvent(new CustomEvent('discarddraft', {detail:{id:tab.id}}));
    tab.item.remove();
    if (tab.editor) { tab.editor.destroy(); tab.editor.container.remove(); }
    else tab.pane.remove();
    if (active === tab) {
        active = tabs.values().next().value;
        if (!byId('tabs').hidden) {
            if (active) activate(active);
            else { fileEvents.dispatchEvent(new CustomEvent('activecomparison', {detail:{id:null, review:null}})); show('tabs'); renderPreview(); }
        }
    }
    return true;
}

const tabMenu = byId('tabMenu');
dismissContextMenu(tabMenu);
const menuButton = byId('tabMenuButton');
let menuTab;
tabMenu.querySelector('[data-copy-path]').replaceWith(copyPathActions(() => menuTab?.item.isConnected ? [menuTab.id] : []));

function showTabMenu(tab, x, y) {
    if (!tab) return;
    menuTab = tab;
    const session = tab.editor?.session;
    tabMenu.querySelector('.menuFields').hidden = !session;
    for (const action of ['duplicate', 'compare']) tabMenu.querySelector('[data-tabs="' + action + '"]').hidden = !session;
    if (session) {
    languageControl.value = session.getMode().$id.replace('ace/mode/', '');
    byId('editorLineEndings').value = session.getDocument().getNewLineCharacter() === '\r\n' ? 'windows' : 'unix';
    }
    for (const button of tabMenu.querySelectorAll('[data-tabs]')) {
        const action = button.dataset.tabs;
        button.disabled = (action === 'copy-link' && tab.isNew) ||
            (action === 'others' && tabs.size === 1) ||
            (action === 'left' && !tab.item.previousElementSibling) ||
            (action === 'right' && !tab.item.nextElementSibling);
    }
    tabMenu.querySelector('[data-tabs="copy-link"]').title = tab.isNew ? 'Save the new file to copy its link' : '';
    tabMenu.showPopover();
    tabMenu.style.left = Math.max(4, Math.min(x, innerWidth - tabMenu.offsetWidth - 4)) + 'px';
    tabMenu.style.top = Math.max(4, Math.min(y, innerHeight - tabMenu.offsetHeight - 4)) + 'px';
    tabMenu.querySelector('button').focus({preventScroll:true});
}

menuButton.onclick = () => {
    const box = menuButton.getBoundingClientRect();
    showTabMenu(active, box.left, box.bottom);
};
function duplicateTab(tab) {
    const directory = tab.id.slice(0, tab.id.lastIndexOf('/') + 1);
    const name = tab.id.slice(directory.length);
    const dot = name.lastIndexOf('.');
    const stem = dot > 0 ? name.slice(0, dot) : name;
    const extension = dot > 0 ? name.slice(dot) : '';
    let copy = stem + '-copy' + extension;
    for (let i = 2; tabs.has(directory + copy) || hasNode(directory + copy); i++) {
        copy = stem + '-copy-' + i + extension;
    }
    const content = tab.editor.getValue();
    askName('Duplicate tab', copy, value => {
        const id = directory + value;
        if (!value.trim() || value === '.' || value === '..' || /[\/\\]/.test(value)) {
            return notify('Enter a file name in the same folder.', true);
        }
        if (tabs.has(id) || hasNode(id)) return notify('That name is already in use.', true);
        openEditor(id, encode(content), id, true);
        tabs.get(id).item.classList.add('unsaved');
    }, tab.open);
}

async function compareTab(tab) {
    const choices = [...tabs.values()].filter(other => other !== tab && other.editor).map(other => ({
        name:other.id, text:other.editor.getValue()
    }));
    if (!tab.isNew) {
        try {
            const data = await request(routeUrl('files', {operation:'get_content', id:tab.id}));
            if (data.editable) choices.unshift({name:'Saved file', text:decodeText(data.content)});
        } catch (error) {
            if (!choices.length) return fail(error);
        }
    }
    if (!tab.item.isConnected) return;
    if (!choices.length) return notify('Open another text file to compare this draft.', true);
    showDiff('Compare changes', tab.id, tab.editor.getValue(), choices, tab.open, true);
}

tabMenu.onclick = async event => {
    const action = event.target.closest('[data-tabs]')?.dataset.tabs;
    if (!action || !menuTab?.item.isConnected) return;
    tabMenu.hidePopover();
    if (action === 'copy-link') return copyLinks([menuTab.id]);
    if (action === 'duplicate') return duplicateTab(menuTab);
    if (action === 'compare') return compareTab(menuTab);
    // Renaming a file can change Map insertion order. Follow the visible tab order.
    const all = Array.from(byId('filesTab').children, item => item._tab);
    const index = all.indexOf(menuTab);
    const selected = {
        close: [menuTab],
        all,
        others: all.filter(tab => tab !== menuTab),
        left: all.slice(0, index),
        right: all.slice(index + 1)
    };
    for (const tab of selected[action]) if (!await close(tab)) break;
};

function setPath(tab, id) {
    tab.id = id;
    tab.open.title = id;
    tab.item.querySelector('.close-tab').setAttribute('aria-label', 'Close ' + id);
    tab.open.textContent = id.split('/').pop();
    const extension = id.slice(id.lastIndexOf('.') + 1).toLowerCase();
    tab.extension = extension === 'markdown' ? 'md' : extension;
    tab.editor.session.setMode(modes.get(extension) ?? 'ace/mode/text');
    tabs.set(id, tab);
    if (tab === active) renderPreview();
}

fileEvents.addEventListener('pathchange', ({detail: {from, to}}) => {
    for (const tab of [...tabs.values()]) {
        if (tab.kind === 'diff') continue;
        if (tab.id !== from && !tab.id.startsWith(from + '/')) continue;
        const next = to && to + tab.id.slice(from.length);
        if (!next || tabs.has(next)) {
            // A retained draft must use exclusive creation if the old path is reused.
            if (tab.item.classList.contains('unsaved')) tab.isNew = true;
            else close(tab);
            continue;
        }
        tabs.delete(tab.id);
        setPath(tab, next);
    }
});

function decodeText(content) {
    return new TextDecoder('utf-8', {fatal: true, ignoreBOM: true}).decode(Uint8Array.from(atob(content), ch => ch.charCodeAt(0)));
}

export async function refreshRestoredTab(id) {
    const tab = tabs.get(id);
    const canRefresh = () => tab && tabs.get(id) === tab && !tab.isNew && !tab.saving && !tab.item.classList.contains('unsaved');
    if (!canRefresh()) return;
    const data = await request(routeUrl('files', {operation:'get_content', id}));
    if (!canRefresh() || !data.editable) return;
    tab.editor.setValue(decodeText(data.content), -1);
    tab.item.classList.remove('unsaved');
    tab.revision = data.info.revision;
    tab.info = data.info;
    tab.details = metadata(data.info);
    if (active === tab && !byId('tabs').hidden) byId('details').textContent = tab.details;
}

export function openEditor(id, content, details, isNew = false, revision = '', historyIndex, info = null) {
    if (activateOpenTab(id, historyIndex)) return;
    const text = decodeText(content);
    const item = document.createElement('div');
    item.className = 'tab';
    const open = document.createElement('button');
    open.className = 'open';
    const remove = document.createElement('button');
    remove.className = 'close-tab';
    remove.append(createElement(X, {'aria-hidden':'true'}));
    remove.title = 'Close';
    item.append(open, remove);
    byId('filesTab').append(item);
    const pane = document.createElement('div');
    pane.className = 'editor';
    byId('myTabContent').append(pane);
    const editor = ace.edit(pane);
    const extension = id.slice(id.lastIndexOf('.') + 1).toLowerCase();
    const previewDefault = extension === 'md' || extension === 'markdown' ? preference('markdown.preview','true') :
        extension === 'json' ? preference('json.preview','true') : 'true';
    const tab = {id, editor, item, open, details, info, isNew, revision, sourceOnly:previewDefault !== 'true'};
    item._tab = tab;
    apply(editor);
    setPath(tab, id);
    editor.setValue(text, -1);
    // The shared shortcut handler owns these bindings, including after they are changed.
    for (const key of ['Ctrl-S', 'Command-S', 'Ctrl-F', 'Command-F', 'Ctrl-,', 'Command-,',
        'Ctrl-H', 'Command-Option-F', 'Ctrl-L', 'Command-L', 'Ctrl-K', 'Command-G',
        'Ctrl-Shift-K', 'Command-Shift-G', 'Ctrl-/', 'Command-/', 'Ctrl-Z', 'Command-Z',
        'Ctrl-Shift-Z', 'Command-Shift-Z', 'Ctrl-Y', 'Command-Y']) editor.commands.bindKey(key, null);
    editor.on('change', () => {
        item.classList.add('unsaved');
        cursor(tab);
        if (active !== tab || panel.hidden || tab.fromGrid) return;
        clearTimeout(renderTimer);
        panel.inert = true;
        renderTimer = setTimeout(renderPreview, 160);
    });
    editor.selection.on('changeCursor', () => cursor(tab));
    editor.selection.on('changeSelection', () => cursor(tab));
    editor.session.on('changeMode', () => cursor(tab));
    item.oncontextmenu = event => {
        event.preventDefault();
        showTabMenu(tab, event.clientX, event.clientY);
    };
    open.onkeydown = event => {
        if (event.key !== 'ContextMenu' && !(event.shiftKey && event.key === 'F10')) return;
        event.preventDefault();
        const box = item.getBoundingClientRect();
        showTabMenu(tab, box.left, box.bottom);
    };
    open.onclick = () => activate(tab);
    remove.onclick = () => close(tab);
    activate(tab, historyIndex);
}



export async function applyComparisonToEditor(id, text) {
    let tab = tabs.get(id);
    if (tab?.item.classList.contains('unsaved') && !await decide('Replace unsaved editor changes to ' + id + ' with this comparison draft?', 'Replace', tab.item)) return false;
    if (!tab) {
        const data = await request(routeUrl('files', {operation:'get_content', id}));
        if (!data.editable) throw new Error('This file cannot be edited as text.');
        await loadAce();
        openEditor(id, data.content, metadata(data.info), false, data.info.revision, undefined, data.info);
        tab = tabs.get(id);
    } else activate(tab);
    if (tab.editor.getValue() !== text) tab.editor.setValue(text, -1);
    return true;
}

// Comparisons have their own identity and lifecycle, independent of the editable file.
export function openSourceDiff(key, id, build, review) {
    let tab = tabs.get(key);
    if (!tab) {
        const item = document.createElement('div');
        item.className = 'tab diffTab';
        const open = document.createElement('button');
        open.className = 'open';
        open.title = id;
        open.textContent = id.split('/').pop() + ' ↔';
        const remove = document.createElement('button');
        remove.className = 'close-tab';
        remove.title = 'Close';
        remove.setAttribute('aria-label', 'Close comparison ' + id);
        remove.append(createElement(X, {'aria-hidden':'true'}));
        item.append(open, remove);
        const pane = document.createElement('section');
        pane.className = 'sourceDiffView';
        pane.tabIndex = -1;
        pane.setAttribute('aria-label', 'Comparison for ' + id);
        byId('filesTab').append(item);
        byId('myTabContent').append(pane);
        tab = {key, id, kind:'diff', item, open, pane, details:'Comparing ' + id};
        pane._comparisonTab = item;
        item._tab = tab;
        tabs.set(key, tab);
        open.onclick = () => activate(tab);
        remove.onclick = () => close(tab);
        item.oncontextmenu = event => { event.preventDefault(); showTabMenu(tab, event.clientX, event.clientY); };
        open.onkeydown = event => {
            if (event.key !== 'ContextMenu' && !(event.shiftKey && event.key === 'F10')) return;
            event.preventDefault();
            const box = item.getBoundingClientRect();
            showTabMenu(tab, box.left, box.bottom);
        };
    }
    if (!tab.item.classList.contains('unsaved')) tab.review = review;
    if (!tab.item.classList.contains('unsaved')) build(tab.pane);
    activate(tab);
    return tab.pane;
}

export function newTab(directory) {
    let id;
    do {
        id = (directory === '/' ? '' : directory + '/') + 'new_file_' + (++counter) + '.txt';
    } while (tabs.has(id) || hasNode(id));
    openEditor(id, '', id, true);
}

new ResizeObserver(() => active?.editor?.resize()).observe(byId('myTabContent'));
