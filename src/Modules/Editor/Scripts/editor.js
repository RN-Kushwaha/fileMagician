import { routeUrl } from '../../../Shared/Scripts/routes.js';
/**
 * Manage Ace tabs, preferences and save shortcuts. Each open tab tracks its path,
 * revision and unsaved edits across explorer moves and renames.
 */
import { createElement, X, Eye, CodeXml, Table2 } from 'lucide';
import { decide } from '../../../Shared/Scripts/panels.js';
import { showDiff } from '../../SourceControl/Scripts/split.js';
import { askName, hasNode, refreshChanges } from '../../Files/Scripts/tree.ts';
import { copyLinks, copyPathActions } from '../../Files/Scripts/clipboard.js';
import { byId, fail, fileEvents, metadata, notify, request, setStatusDetails, show } from '../../../Shared/Scripts/api.js';
import { languages } from './languages.js';
import { loadAce as loadAceRuntime } from './aceLoader.js';
import { preference } from '../../../Shared/Scripts/preferences.js';
import { editorPreferences } from './editor-preferences.js';
import { decodeContent, encodeContent, encodings } from './encoding.js';
import { binding, shortcutAction, shortcutLabel } from '../../../Shared/Scripts/keybindings.js';
import { dismissContextMenu } from '../../../Shared/Scripts/overlay-motion.js';
import { drafts, draftsEnabled, removeDraft, setDraftsEnabled, storeDraft } from './drafts.js';
import { closeWorkflow, openBatch, openWorkflow, resolveConflict, workflow } from './saveReview.js';

const modes = new Map(Object.values(languages).flatMap(entries =>
    Object.entries(entries).flatMap(([mode,extensions]) => extensions.map(extension => [extension,'ace/mode/' + mode]))));
let ace;

export async function loadAce() {
    ace = await loadAceRuntime();
}

const tabs = new Map();
let settings;
let active;
let counter = 0;
const live = document.body.dataset.saveMode === 'review';
const readOnly = document.body.dataset.saveMode === 'readonly';
const saveButton = byId('saveTab');
const saveLabel = live ? 'Review & Publish' : 'Save file';
let renderTimer;
const panel = byId('livePreview');
const toggle = byId('togglePreview');

async function renderPreview() {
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
        const {preview} = await import('../../Documents/Scripts/preview.js');
        if (active !== tab || panel.hidden) return;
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
        if (active !== tab || panel.hidden) return;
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
    if (tab) setLineEnding(tab, event.target.value);
};
function setLineEnding(tab, value) {
    const session = tab.editor.session, before = session.getValue();
    session.setNewLineMode(value);
    if (session.getValue() !== before) markEdited(tab);
    cursor(tab);
}
saveButton.onclick = () => { if (active?.editor) save(active); };
saveButton.setAttribute('aria-label', saveLabel);
if (live) saveButton.append(Object.assign(document.createElement('span'), {textContent:saveLabel}));
byId('findTab').onclick = () => active?.editor.execCommand('find');
byId('replaceTab').onclick = () => active?.editor.execCommand('replace');
function shortcutTitles() {
    for (const [id, label, action] of [['saveTab',saveLabel,'save'], ['findTab','Find','find'], ['replaceTab','Find and replace','editorReplace']]) {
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
        editorSaveAll:async () => {
            for (const tab of tabs.values()) {
                if (tab.editor && tab.item.classList.contains('unsaved') && !await save(tab, false)) return;
            }
            if (live) openBatch();
        },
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
    if (active && !byId('tabs').hidden) setStatusDetails(active.details);
});

export function activateOpenTab(id, historyIndex) {
    if (!tabs.has(id)) return false;
    activate(tabs.get(id), historyIndex);
    return true;
}

export function goToEditorLine(id, line) {
    if (active?.id === id && active.editor && Number.isInteger(line) && line > 0) active.editor.gotoLine(line,0);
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
    for (const id of ['findTab', 'replaceTab', 'saveTab']) {
        byId(id).disabled = tab.kind === 'diff' || (readOnly && id !== 'findTab');
    }
    showSaveState(tab);
    if (tab.kind === 'diff') { byId('line').textContent = 'Read-only comparison'; byId('line').title = 'This comparison is read-only'; tab.pane.focus({preventScroll:true}); }
    else tab.editor.focus();
    tab.item.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    if (tab.kind !== 'diff') cursor(tab);
}

function statusMenu(name, choices, change) {
    const button = document.createElement('button');
    button.type = 'button';
    button.id = 'status' + name;
    button.className = 'statusField status-control';
    button.setAttribute('aria-haspopup', 'menu');
    button.setAttribute('aria-expanded', 'false');
    const menu = document.createElement('div');
    menu.id = button.id + 'Menu';
    menu.className = 'menu statusMenu';
    menu.setAttribute('popover', 'auto');
    menu.setAttribute('role', 'menu');
    button.setAttribute('aria-controls', menu.id);
    for (const [value, label] of choices) {
        const option = document.createElement('button');
        option.type = 'button';
        option.setAttribute('role', 'menuitemradio');
        option.dataset.value = String(value);
        option.textContent = label;
        option.onclick = () => {
            menu.hidePopover();
            if (active?.editor) change(active, value);
            button.focus();
        };
        menu.append(option);
    }
    button.onclick = () => {
        if (menu.matches(':popover-open')) return menu.hidePopover();
        const rect = button.getBoundingClientRect();
        menu.showPopover();
        menu.style.left = Math.max(8, Math.min(rect.left, innerWidth - menu.offsetWidth - 8)) + 'px';
        menu.style.top = Math.max(8, rect.top - menu.offsetHeight - 4) + 'px';
        (menu.querySelector('[aria-checked="true"]') || menu.firstElementChild)?.focus();
    };
    menu.addEventListener('toggle', () => button.setAttribute('aria-expanded', String(menu.matches(':popover-open'))));
    menu.onkeydown = event => {
        if (event.key === 'Escape') { event.preventDefault(); menu.hidePopover(); button.focus(); return; }
        if (!['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const items = [...menu.querySelectorAll('[role=menuitemradio]')];
        const index = items.indexOf(document.activeElement);
        items[event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 :
            (index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
    };
    return [button, menu];
}

function cursor(tab) {
    if (!tab?.editor || active !== tab || byId('tabs').hidden) return;
    const {row, column} = tab.editor.getCursorPosition();
    const session = tab.editor.session;
    const mode = session.getMode().$id.replace('ace/mode/', '');
    const ending = session.getDocument().getNewLineCharacter() === '\r\n' ? 'windows' : 'unix';
    const line = byId('line');
    if (!line.querySelector('#statusIndent')) {
        const position = document.createElement('span'), language = document.createElement('span');
        position.className = 'statusField status-position'; language.className = 'statusField status-language';
        const [indent, indentMenu] = statusMenu('Indent', [1,2,3,4,6].map(n => [n, String(n)]), (current, width) => {
            current.editor.session.setTabSize(width); cursor(current);
        });
        const [encoding, encodingMenu] = statusMenu('Encoding', encodings, (current, value) => {
            if (current.encoding === value) return;
            current.encoding = value;
            markEdited(current);
            cursor(current);
        });
        const [ending, endingMenu] = statusMenu('Ending', [['unix', 'LF'], ['windows', 'CRLF']], setLineEnding);
        const charset = document.createElement('span'); charset.className = 'statusField status-encoding';
        charset.append(encoding, encodingMenu);
        line.replaceChildren(position, language, indent, indentMenu, charset, ending, endingMenu);
        line.classList.add('editorStatus');
    }
    line.querySelector('.status-position').textContent = 'Ln ' + (row + 1) + ', Col ' + (column + 1);
    line.querySelector('.status-position').title = 'Cursor position: line ' + (row + 1) + ', column ' + (column + 1);
    line.querySelector('.status-language').textContent = mode === 'text' ? 'Plain text' : mode.replace('_', '/');
    line.querySelector('.status-language').title = 'Syntax highlighting: ' + line.querySelector('.status-language').textContent;
    const indent = line.querySelector('#statusIndent');
    indent.textContent = (session.getUseSoftTabs() ? 'Spaces: ' : 'Tab size: ') + session.getTabSize();
    indent.setAttribute('aria-label', 'Indentation width for current file: ' + session.getTabSize());
    indent.title = 'Change indentation width for this file (' + session.getTabSize() + ')';
    for (const option of line.querySelectorAll('#statusIndentMenu [role=menuitemradio]')) {
        const width = Number(option.dataset.value);
        option.textContent = width + (session.getUseSoftTabs() ? (width === 1 ? ' space' : ' spaces') : (width === 1 ? ' column' : ' columns'));
    }
    const encoding = line.querySelector('#statusEncoding');
    encoding.textContent = encodings.find(([value]) => value === tab.encoding)?.[1] || 'UTF-8';
    encoding.setAttribute('aria-label', 'Save with encoding: ' + encoding.textContent);
    encoding.title = 'Change the encoding used when saving (' + encoding.textContent + ')';
    const endingButton = line.querySelector('#statusEnding');
    endingButton.textContent = ending === 'windows' ? 'CRLF' : 'LF';
    endingButton.setAttribute('aria-label', 'Line endings: ' + endingButton.textContent);
    endingButton.title = 'Change line endings (' + endingButton.textContent + ')';
    for (const [name, selected] of [['Indent', String(session.getTabSize())], ['Encoding', tab.encoding], ['Ending', ending]]) {
        for (const option of line.querySelectorAll('#status' + name + 'Menu [role=menuitemradio]')) {
            option.setAttribute('aria-checked', String(option.dataset.value === selected));
        }
    }
    byId('editorLanguage').value = mode;
    byId('editorLineEndings').value = ending;
}

function showSaveState(tab) {
    if (tab === active) byId('editorSaveStatus').textContent = tab.saveState || '';
}
function saveState(tab, state) {
    tab.saveState = state;
    showSaveState(tab);
}
function snapshotOf(tab) {
    return {id:tab.id, text:tab.editor.getValue(), encoding:tab.encoding, base:tab.base,
        baseEncoding:tab.baseEncoding, revision:tab.revision, isNew:tab.isNew};
}
function persistDraft(tab) {
    clearTimeout(tab.draftTimer);
    if (!tab.item.classList.contains('unsaved') || !draftsEnabled()) return;
    const stored = storeDraft(tab.draftKey, snapshotOf(tab));
    if (!tab.saving) saveState(tab, stored ? 'Draft saved in browser' : 'Draft is only in this tab');
}
function markEdited(tab) {
    tab.item.classList.add('unsaved');
    saveState(tab, 'Unsaved edits');
    clearTimeout(tab.draftTimer);
    if (draftsEnabled()) tab.draftTimer = setTimeout(() => persistDraft(tab), 400);
}
window.addEventListener('pagehide', () => {
    for (const tab of tabs.values()) if (tab.editor) persistDraft(tab);
});

async function diskVersion(id) {
    const data = await request(routeUrl('files', {operation:'get_content', id}));
    if (!data.editable || !data.info?.revision) throw new Error('The destination is no longer an editable text file.');
    return {...decodeContent(data.content), revision:data.info.revision};
}

async function mergeTab(tab, snapshot, disk, stillCurrent) {
    if (!stillCurrent()) return;
    saveState(tab,'Merge needed');
    const merged = await resolveConflict(snapshot,disk,tab.open);
    if (merged === null || !stillCurrent()) return;
    tab.base = disk.text;
    tab.baseEncoding = disk.encoding;
    tab.revision = disk.revision;
    tab.isNew = false;
    const session = tab.editor.session;
    const endRow = session.getLength() - 1;
    session.replace({start:{row:0,column:0},end:{row:endRow,column:session.getLine(endRow).length}}, merged);
    markEdited(tab);
    notify(live ? 'Merge applied. Stage it again before publishing.' : 'Merge applied. Save when ready.');
}

function saved(tab, snapshot, revision, published = false) {
    tab.revision = revision;
    tab.base = snapshot.text;
    tab.baseEncoding = snapshot.encoding;
    tab.staged = null;
    const created = tab.isNew;
    tab.isNew = false;
    if (created && tab === active && !byId('tabs').hidden) {
        renderPreview();
        fileEvents.dispatchEvent(new CustomEvent('draftsaved', {detail:{id:tab.id}}));
    }
    if (tab.editor.getValue() === snapshot.text && tab.encoding === snapshot.encoding) {
        tab.item.classList.remove('unsaved');
        removeDraft(tab.draftKey);
        saveState(tab,published ? 'Published to live site' : 'Saved to disk');
    } else {
        markEdited(tab);
        persistDraft(tab);
    }
}

async function save(tab, review = true) {
    if (readOnly || tab.saving || !tab.editor) return false;
    tab.saving = true;
    const snapshot = snapshotOf(tab);
    const {id,text,encoding} = snapshot;
    const sameDestination = () => tab.item.isConnected && tab.id === id && tab.isNew === snapshot.isNew
        && tab.revision === snapshot.revision;
    const stillCurrent = () => sameDestination() && tab.editor.getValue() === text && tab.encoding === encoding;
    try {
        if (live && tab.staged?.text === text && tab.staged.encoding === encoding && tab.staged.revision === tab.revision) {
            if (review) openBatch(tab.open);
            return true;
        }
        if (!snapshot.isNew && !tab.staged && text === snapshot.base && encoding === snapshot.baseEncoding) {
            tab.item.classList.remove('unsaved');
            removeDraft(tab.draftKey);
            saveState(tab,'No changes to save');
            if (live && review) openBatch(tab.open);
            return true;
        }
        saveState(tab, live ? 'Staging…' : 'Saving…');
        const result = await request(routeUrl('files', {operation:live ? 'stage_content' : 'save_content'}), {
            id, newfile: snapshot.isNew ? 1 : 0, content: encodeContent(text, encoding),
            revision: snapshot.revision, staged:tab.staged?.token ?? ''
        });
        if (!sameDestination()) return false;
        if (live) {
            tab.staged = {...snapshot, token:result.queue.find(entry => entry.id === id).token};
            if (stillCurrent()) {
                tab.item.classList.remove('unsaved');
                removeDraft(tab.draftKey);
                saveState(tab,'Staged for publish');
            }
            if (review) openBatch(tab.open);
        } else {
            if (tab.isNew) refreshChanges([{to:id}]);
            saved(tab,snapshot,result.revision);
            notify('File saved.');
        }
        return true;
    } catch (error) {
        if (error.status === 409 && stillCurrent()) {
            try { await mergeTab(tab,snapshot,await diskVersion(id),stillCurrent); return false; }
            catch (readError) { error = readError; }
        }
        saveState(tab,live ? 'Publish failed' : 'Save failed');
        fail(error);
        return false;
    }
    finally {
        tab.saving = false;
        if (tab.saveState === 'Unsaved edits') persistDraft(tab);
        cursor(tab);
    }
}

async function close(tab) {
    if (tab.saving) return false;
    if (tab.item.classList.contains('unsaved') && !await decide('Discard changes to ' + tab.id + '?', 'Discard', tab.item)) return false;
    tabs.delete(tab.key || tab.id);
    clearTimeout(tab.draftTimer);
    removeDraft(tab.draftKey);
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

fileEvents.addEventListener('batchmerge',async ({detail:{item,base,draft}}) => {
    try {
        let tab = tabs.get(item.id);
        const occupied = () => tab?.saving || tab?.item.classList.contains('unsaved');
        if (occupied()) return notify('Save or close the open draft before opening the staged copy.',true);
        let disk;
        try { disk = await diskVersion(item.id); }
        catch (error) { if (error.status !== 404) throw error; }
        await loadAce();
        tab = tabs.get(item.id);
        if (occupied()) return notify('The open editor changed while loading this draft.',true);
        if (!tab) {
            openEditor(item.id, encodeContent(base.text,base.encoding), item.id, item.before === null,item.before ?? '');
            tab = tabs.get(item.id);
        }
        tab.base = base.text;
        tab.baseEncoding = base.encoding;
        tab.revision = item.before ?? '';
        tab.isNew = item.before === null;
        tab.encoding = draft.encoding;
        tab.editor.setValue(draft.text,-1);
        const snapshot = snapshotOf(tab);
        tab.staged = {...snapshot,token:item.token};
        tab.item.classList.remove('unsaved');
        removeDraft(tab.draftKey);
        saveState(tab,'Staged for publish');
        activate(tab);
        if (disk && disk.revision !== item.before) {
            tab.saving = true;
            try {
                await mergeTab(tab,snapshot,disk,() => tab.item.isConnected && tab.id === item.id
                    && tab.editor.getValue() === snapshot.text && tab.encoding === snapshot.encoding);
            } finally { tab.saving = false; }
        } else if (!disk && item.before !== null) {
            tab.base = '';
            tab.revision = '';
            tab.isNew = true;
            markEdited(tab);
            notify('The live file was removed. Stage it again to review it as a new file.',true);
        }
    } catch (error) { fail(error); }
});
fileEvents.addEventListener('batchpublished',({detail}) => {
    for (const item of detail) {
        const tab = tabs.get(item.id);
        if (tab?.staged?.token === item.token) saved(tab,tab.staged,item.revision,true);
        else if (tab) refreshRestoredTab(item.id).catch(fail);
    }
});
fileEvents.addEventListener('batchdiscard',({detail}) => {
    const tab = tabs.get(detail.id);
    if (tab?.staged?.token !== detail.token) return;
    tab.staged = null;
    markEdited(tab);
});
fileEvents.addEventListener('batchrestored',({detail}) => {
    for (const id of detail) {
        refreshRestoredTab(id).catch(error => {
            if (error.status === 404) fileEvents.dispatchEvent(new CustomEvent('pathchange',{detail:{from:id,to:null}}));
            else fail(error);
        });
    }
});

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
        openEditor(id, encodeContent(content, tab.encoding), id, true);
        markEdited(tabs.get(id));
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
        if (tab.staged) {
            tab.staged = null;
            markEdited(tab);
        }
        if (!next || tabs.has(next)) {
            // A retained draft must use exclusive creation if the old path is reused.
            if (tab.item.classList.contains('unsaved')) {
                tab.isNew = true;
                tab.revision = '';
                tab.base = '';
                persistDraft(tab);
            }
            else close(tab);
            continue;
        }
        tabs.delete(tab.id);
        setPath(tab, next);
        persistDraft(tab);
    }
});

function decodeText(content) { return decodeContent(content).text; }

export async function refreshRestoredTab(id) {
    const tab = tabs.get(id);
    const canRefresh = () => tab && tabs.get(id) === tab && !tab.isNew && !tab.saving && !tab.staged && !tab.item.classList.contains('unsaved');
    if (!canRefresh()) return;
    const data = await request(routeUrl('files', {operation:'get_content', id}));
    if (!canRefresh() || !data.editable) return;
    const decoded = decodeContent(data.content);
    tab.editor.setValue(decoded.text, -1);
    tab.encoding = decoded.encoding;
    tab.item.classList.remove('unsaved');
    tab.revision = data.info.revision;
    tab.base = decoded.text;
    tab.baseEncoding = decoded.encoding;
    tab.info = data.info;
    tab.details = metadata(data.info);
    if (active === tab && !byId('tabs').hidden) { setStatusDetails(tab.details); cursor(tab); }
}

export function openEditor(id, content, details, isNew = false, revision = '', historyIndex, info = null) {
    if (activateOpenTab(id, historyIndex)) return;
    const {text, encoding} = decodeContent(content);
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
    const tab = {id, editor, item, open, details, info, isNew, revision, encoding, base:isNew ? '' : text,
        baseEncoding:encoding, draftKey:crypto.randomUUID(), sourceOnly:previewDefault !== 'true'};
    item._tab = tab;
    apply(editor);
    if (readOnly) editor.setReadOnly(true);
    setPath(tab, id);
    editor.setValue(text, -1);
    // The shared shortcut handler owns these bindings, including after they are changed.
    for (const key of ['Ctrl-S', 'Command-S', 'Ctrl-F', 'Command-F', 'Ctrl-,', 'Command-,',
        'Ctrl-H', 'Command-Option-F', 'Ctrl-L', 'Command-L', 'Ctrl-K', 'Command-G',
        'Ctrl-Shift-K', 'Command-Shift-G', 'Ctrl-/', 'Command-/', 'Ctrl-Z', 'Command-Z',
        'Ctrl-Shift-Z', 'Command-Shift-Z', 'Ctrl-Y', 'Command-Y']) editor.commands.bindKey(key, null);
    editor.on('change', () => {
        markEdited(tab);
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

async function recoverDraft(draft, trigger) {
    try {
        let tab = tabs.get(draft.id);
        if (tab?.saving || tab?.item.classList.contains('unsaved')) {
            notify('Save or close the open draft before recovering this copy.',true);
            return;
        }
        let disk;
        if (!draft.isNew) {
            try { disk = await diskVersion(draft.id); }
            catch (error) { if (error.status !== 404) throw error; }
        }
        if (!trigger.isConnected || !trigger.closest('[open]')) return;
        tab = tabs.get(draft.id);
        if (tab?.saving || tab?.item.classList.contains('unsaved')) {
            notify('The open editor changed while loading this draft.',true);
            return;
        }
        if (!tab) {
            await loadAce();
            if (!trigger.isConnected || !trigger.closest('[open]') || tabs.has(draft.id)) return;
            openEditor(draft.id, encodeContent(disk?.text ?? '', disk?.encoding ?? draft.encoding),
                draft.id, !disk, disk?.revision ?? '');
            tab = tabs.get(draft.id);
        }
        tab.base = disk ? draft.base : '';
        tab.baseEncoding = draft.baseEncoding;
        tab.revision = disk ? draft.revision : '';
        tab.isNew = !disk;
        tab.encoding = draft.encoding;
        tab.editor.setValue(draft.text, -1);
        markEdited(tab);
        const copied = storeDraft(tab.draftKey,snapshotOf(tab));
        if (copied && ![...tabs.values()].some(open => open.draftKey === draft.key)) removeDraft(draft.key);
        closeWorkflow();
        activate(tab);
        if (disk && disk.revision !== draft.revision) notify('Draft recovered. Save to compare it with the current file.');
        else notify('Draft recovered.');
    } catch (error) { fail(error); }
}

const recoverButton = byId('recoverDrafts');
drafts(); // Expire saved copies when the workspace opens.
function renderDrafts(body) {
    body.replaceChildren();
    const label = document.createElement('label');
    label.className = 'draftPreference';
    const checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.checked = draftsEnabled();
    label.append(checkbox,' Keep drafts in this browser');
    const note = document.createElement('p');
    note.textContent = 'Turn this on only on a trusted browser. Drafts never go to the server and expire after seven days. Sensitive paths and large drafts are skipped. Turning this off clears stored drafts for this workspace.';
    body.append(label,note);
    checkbox.onchange = () => {
        try { setDraftsEnabled(checkbox.checked); }
        catch (error) { fail(error); }
        if (!draftsEnabled()) {
            for (const tab of tabs.values()) if (tab.saveState === 'Draft saved in browser') saveState(tab,'Unsaved edits');
        }
        renderDrafts(body);
        body.querySelector('input')?.focus();
    };
    const entries = drafts();
    if (!entries.length) body.append(Object.assign(document.createElement('p'), {textContent:'No recoverable drafts.'}));
    for (const draft of entries) {
        const row = document.createElement('section');
        row.className = 'draftEntry';
        const name = Object.assign(document.createElement('strong'), {textContent:draft.id});
        const time = Object.assign(document.createElement('time'), {textContent:new Date(draft.updated).toLocaleString()});
        const restore = Object.assign(document.createElement('button'), {type:'button', textContent:'Recover'});
        restore.onclick = () => recoverDraft(draft,restore);
        const discard = Object.assign(document.createElement('button'), {type:'button', textContent:'Discard saved copy'});
        discard.onclick = async () => {
            if (!await decide('Discard this saved copy of ' + draft.id + '?', 'Discard', discard)) return;
            removeDraft(draft.key);
            row.remove();
        };
        row.append(name,time,restore,discard);
        body.append(row);
    }
}
recoverButton.onclick = () => {
    for (const tab of tabs.values()) if (tab.editor) persistDraft(tab);
    renderDrafts(workflow('Recoverable drafts'));
    openWorkflow(recoverButton);
};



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
    if (readOnly) return;
    let id;
    do {
        id = (directory === '/' ? '' : directory + '/') + 'new_file_' + (++counter) + '.txt';
    } while (tabs.has(id) || hasNode(id));
    openEditor(id, '', id, true);
}

new ResizeObserver(() => active?.editor?.resize()).observe(byId('myTabContent'));
