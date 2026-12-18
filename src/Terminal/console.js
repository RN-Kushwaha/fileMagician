/**
 * Coordinate terminal tabs, pane focus and the optional provider. Workspace
 * commands use the file API. A provider handles its own keys and authentication.
 */
import './hosting.js';
import { createElement, X, Maximize, Minimize, ZoomIn, ZoomOut } from 'lucide';
import { byId, csrf, fileEvents, fail } from '../Shared/api.js';
import { workspace } from './workspace.js';
import { layout } from './layout.js';

const panel = byId('console');
const toggle = byId('consoleButton');
const expand = byId('expandConsole');
const provider = byId('providerLink');
const workspaceMode = byId('workspaceMode');
const systemMode = byId('systemMode');
const port = Number(systemMode?.dataset.port);
const fontDown = byId('terminalFontDown'), fontUp = byId('terminalFontUp');
const defaultFontSize = 14, minFontSize = 9, maxFontSize = 28;
const fontKey = 'fileMagician.terminalFontSize';
const tabs = [];
let active, counter = 0, screens;
let fontSize = defaultFontSize;
try {
    const saved = Number(localStorage.getItem(fontKey));
    if (Number.isInteger(saved) && saved >= minFontSize && saved <= maxFontSize) fontSize = saved;
} catch { /* The font size still works without browser storage. */ }
function el(tag, cls, parent) {
    const element = document.createElement(tag);
    element.className = cls;
    parent.append(element);
    return element;
}

function fullscreen(on) {
    panel.classList.toggle('expanded',on);
    expand.replaceChildren(createElement(on ? Minimize : Maximize));
    expand.title = on ? 'Restore terminal' : 'Fullscreen (Alt+Enter)';
    expand.setAttribute('aria-label',expand.title);
    expand.setAttribute('aria-pressed',String(on));
}
function restore() {
    if (document.fullscreenElement === panel) document.exitFullscreen().catch(() => {});
    fullscreen(false);
}
expand.onclick = () => {
    if (panel.classList.contains('expanded')) restore();
    else {
        fullscreen(true);
        // Embedded browsers may only allow filling the page viewport.
        if (document.fullscreenEnabled) panel.requestFullscreen().catch(() => {});
    }
    focusPane();
};
document.addEventListener('fullscreenchange',() => fullscreen(document.fullscreenElement === panel));

function hide() {
    restore();
    panel.hidden = true;
    toggle.setAttribute('aria-expanded','false');
    const overflow = byId('sidebarOverflow');
    (overflow?.contains(toggle) && !overflow.matches(':popover-open') ? byId('sidebarMore') : toggle).focus();
}
function closeTab(tab) {
    const index = tabs.indexOf(tab);
    tabs.splice(index,1);
    for (const pane of tab.panes) dispose(pane);
    tab.view.remove();
    tab.item.remove();
    if (!tabs.length) { active = undefined; hide(); }
    else activate(tab === active ? tabs[Math.min(index,tabs.length-1)] : active);
}
function closePane(tab, pane) {
    if (tab.panes.length === 1) return closeTab(tab);
    tab.panes.splice(tab.panes.indexOf(pane),1);
    tab.layout.remove(pane);
    dispose(pane);
    pane.element.remove();
    choose(tab,tab.panes.at(-1));
    focusPane();
}
function focusPane() {
    const pane = active?.selected;
    if (!pane || panel.hidden) return;
    if (pane.system) (pane.localScreen || pane.frame).focus();
    else pane.screen.focus();
}
function choose(tab,pane) {
    tab.selected = pane;
    for (const item of tab.panes) item.element.classList.toggle('focused',item === pane);
    workspaceMode?.setAttribute('aria-pressed',String(!pane.system));
    systemMode?.setAttribute('aria-pressed',String(pane.system));
    if (provider) provider.hidden = !pane.system;
    byId('closePane').disabled = tab.panes.length === 1;
    updateFontControls();
    byId('consoleHint').textContent = tab.panes.length > 1 ?
        'Pane ' + (tab.panes.indexOf(pane)+1) + ' of ' + tab.panes.length : '';
}

function updateFontControls() {
    const external = active?.selected.system && !port;
    fontDown.disabled = external || fontSize <= minFontSize;
    fontUp.disabled = external || fontSize >= maxFontSize;
    fontDown.title = external ? 'Use the provider’s font settings' : 'Decrease terminal font size (' + fontSize + ' px)';
    fontUp.title = external ? 'Use the provider’s font settings' : 'Increase terminal font size (' + fontSize + ' px)';
}

function resizeFont(value) {
    if (active?.selected.system && !port) return;
    fontSize = Math.max(minFontSize, Math.min(maxFontSize, value));
    try { localStorage.setItem(fontKey, String(fontSize)); } catch { /* Keep this session's size. */ }
    for (const tab of tabs) for (const pane of tab.panes) {
        pane.screen.setFontSize(fontSize);
        pane.localScreen?.setFontSize(fontSize);
    }
    updateFontControls();
    focusPane();
}
function activate(tab) {
    active = tab;
    for (const item of tabs) {
        item.view.hidden = item !== tab;
        item.button.setAttribute('aria-selected',String(item === tab));
        item.button.tabIndex = item === tab ? 0 : -1;
    }
    tab.item.scrollIntoView({block:'nearest',inline:'nearest'});
    choose(tab,tab.selected);
    focusPane();
}
function rename(tab) {
    if (tab.item.querySelector('input')) return;
    const input = el('input','tabRename',tab.item);
    tab.button.before(input);
    input.maxLength = 40;
    input.value = tab.name.textContent;
    input.setAttribute('aria-label','Terminal tab name');
    tab.button.hidden = true;
    input.onkeydown = event => {
        event.stopPropagation();
        if (event.key === 'Escape') input.value = '';
        else if (event.key !== 'Enter') return;
        input.blur();
        focusPane();
    };
    input.onblur = () => {
        if (input.value.trim()) tab.name.textContent = input.value.trim();
        input.remove();
        tab.button.hidden = false;
    };
    input.select();
}
function dispose(pane) {
    pane.screen.dispose();
    pane.localScreen?.dispose();
}

function switchMode(system) {
    const pane = active.selected;
    if (system && port && !pane.localScreen) {
        pane.localContainer = el('div','workspaceScreen',pane.element);
        pane.localScreen = screens.systemScreen(pane.localContainer, port, csrf, fontSize);
    } else if (system && provider && !pane.frame) {
        const frame = el('iframe','providerFrame',pane.element);
        frame.title = 'System terminal · ' + provider.host;
        frame.referrerPolicy = 'no-referrer';
        frame.setAttribute('sandbox','allow-scripts allow-forms allow-same-origin');
        frame.src = provider.href;
        pane.frame = frame;
    }
    pane.system = system;
    pane.container.hidden = system;
    if (pane.frame) pane.frame.hidden = !system;
    if (pane.localContainer) pane.localContainer.hidden = !system;
    choose(active,pane);
    focusPane();
}
if (systemMode) {
    systemMode.onclick = () => switchMode(true);
    workspaceMode.onclick = () => switchMode(false);
}
fontDown.append(createElement(ZoomOut, {'aria-hidden':'true'}));
fontUp.append(createElement(ZoomIn, {'aria-hidden':'true'}));
fontDown.onclick = () => resizeFont(fontSize - 1);
fontUp.onclick = () => resizeFont(fontSize + 1);
byId('minimizeConsole').onclick = hide;
byId('closeConsole').onclick = () => {
    for (const tab of [...tabs]) closeTab(tab);
};
byId('closePane').onclick = () => closePane(active,active.selected);
const grip = byId('terminalGrip');
function setHeight(height) {
    panel.style.setProperty('--panel-height',Math.min(innerHeight*0.84,Math.max(180,height))+'px');
}
grip.onpointerdown = event => grip.setPointerCapture(event.pointerId);
grip.onpointermove = event => {
    if (grip.hasPointerCapture(event.pointerId)) setHeight(panel.getBoundingClientRect().bottom - event.clientY);
};
grip.ondblclick = () => panel.style.removeProperty('--panel-height');
grip.onkeydown = event => {
    if (['ArrowUp','ArrowDown'].includes(event.key)) {
        event.preventDefault();
        setHeight(panel.offsetHeight + (event.key === 'ArrowUp' ? 30 : -30));
    }
};

function layoutControls() {
    const narrow = matchMedia('(max-width: 640px)');
    const tools = byId('terminalTools'), more = byId('terminalMore'), overflow = byId('terminalOverflow');
    const help = byId('terminalHelp'), shortcuts = byId('terminalShortcuts');
    function position(menu, button) {
        menu.addEventListener('beforetoggle', event => {
            if (event.newState !== 'open') return;
            const {top,bottom} = button.getBoundingClientRect();
            const above = top > innerHeight / 2;
            const limit = above ? top - 12 : innerHeight - bottom - 12;
            menu.style.inset = above ? 'auto 8px ' + (innerHeight - top + 4) + 'px auto' : (bottom + 4) + 'px 8px auto auto';
            menu.style.maxHeight = limit + 'px';
        });
    }
    position(overflow, more);
    position(shortcuts, help);
    function arrange() {
        if (overflow.matches(':popover-open')) overflow.hidePopover();
        more.hidden = !narrow.matches;
        if (narrow.matches) overflow.append(tools);
        else more.before(tools);
    }
    narrow.addEventListener('change', arrange);
    overflow.addEventListener('click', event => {
        if (event.target.closest('button:not(:disabled),a')) overflow.hidePopover();
    }, true);
    arrange();
}

// Cross-origin frames own pointer events. Observe only which frame gained focus.
window.addEventListener('blur',() => setTimeout(() => {
    const pane = active?.panes.find(item => item.frame === document.activeElement);
    if (pane) choose(active,pane);
},0));
fileEvents.addEventListener('pathchange',({detail}) => {
    for (const tab of tabs) for (const pane of tab.panes) {
        if (pane.session.moved(detail)) pane.screen.redraw();
    }
});

export function startConsole(directory, open, refresh) {
    layoutControls();
    function createPane(tab, path) {
        const element = el('div','terminalPane',tab.view);
        const container = el('div','workspaceScreen',element);
        const session = workspace(path,open,refresh,systemMode);
        const pane = {element,container,session,system:false};
        pane.screen = screens.screen(container,session,() => closePane(tab,pane),fontSize);
        element.addEventListener('focusin',() => choose(tab,pane));
        element.onpointerdown = () => choose(tab,pane);
        tab.panes.push(pane);
        return pane;
    }
    function newTab() {
        const system = active?.selected.system;
        const item = el('div','terminalTab',byId('terminalTabs'));
        const button = el('button','activateTerminal',item);
        button.setAttribute('role','tab');
        button.title = 'Double-click to rename';
        const name = el('span','terminalName',button);
        name.textContent = 'Terminal ' + (++counter);
        const close = el('button','closeTerminalTab',item);
        close.setAttribute('aria-label','Close tab');
        close.title = 'Close tab';
        close.append(createElement(X));
        const view = el('div','terminalView',byId('transcript'));
        view.setAttribute('role','tabpanel');
        view.id = 'terminal-view-' + counter;
        button.setAttribute('aria-controls',view.id);
        const tab = {item,button,name,view,panes:[]};
        tab.selected = createPane(tab,active?.selected.session.directory ?? directory());
        tab.layout = layout(view,tab.selected);
        button.onclick = () => activate(tab);
        button.ondblclick = () => rename(tab);
        close.onclick = () => closeTab(tab);
        tabs.push(tab);
        activate(tab);
        if (system) switchMode(true);
    }
    function split(vertical) {
        const pane = active.selected;
        const other = createPane(active,pane.session.directory);
        active.layout.split(pane,other,vertical);
        choose(active,other);
        if (pane.system) switchMode(true);
        else focusPane();
    }
    byId('newConsole').onclick = newTab;
    byId('splitRight').onclick = () => split(true);
    byId('splitDown').onclick = () => split(false);
    toggle.onclick = async () => {
        if (!panel.hidden) return hide();
        toggle.disabled = true;
        try {
            screens ??= await import('./screen.js');
            panel.hidden = false;
            toggle.setAttribute('aria-expanded','true');
            if (active) activate(active);
            else newTab();
        } catch (error) { hide(); fail(error); }
        finally { toggle.disabled = false; }
    };
    document.addEventListener('keydown',event => {
        if (event.target.closest('.tabRename,.drawer,.inlinePanel')) return;
        const {code,ctrlKey:ctrl,metaKey:meta,shiftKey:shift,altKey:alt} = event;
        const shortcut = ctrl && code === 'Backquote';
        if (!shortcut && (panel.hidden || !panel.contains(event.target) || !active)) return;
        const next = (items,selected,step) => items[(items.indexOf(selected)+step+items.length)%items.length];
        let action;
        if (shortcut) action = () => toggle.click();
        else if (code === 'F2') action = () => rename(active);
        else if ((ctrl || meta) && !alt && ['Equal','Minus','Digit0','NumpadAdd','NumpadSubtract','Numpad0'].includes(code)) {
            const delta = code === 'Minus' || code === 'NumpadSubtract' ? -1 : 1;
            action = () => resizeFont(code.endsWith('0') ? defaultFontSize : fontSize + delta);
        }
        else if (code === 'Escape' && panel.classList.contains('expanded') && !document.querySelector(':popover-open')) action = restore;
        else if ((alt || (ctrl && shift)) && code === 'KeyT') action = newTab;
        else if ((alt || (ctrl && shift)) && code === 'KeyW') action = () => closePane(active,active.selected);
        else if (alt && code === 'KeyD') action = () => split(!shift);
        else if (alt && code === 'Enter') action = () => expand.click();
        else if (alt && /^Digit[1-9]$/.test(code)) {
            const tab = tabs[Number(code.slice(-1))-1];
            if (tab) action = () => activate(tab);
        } else if (ctrl && ['PageUp','PageDown'].includes(code)) {
            action = () => activate(next(tabs,active,code === 'PageUp' ? -1 : 1));
        } else if (alt && code.startsWith('Arrow')) {
            action = () => {
                choose(active,next(active.panes,active.selected,['ArrowLeft','ArrowUp'].includes(code) ? -1 : 1));
                focusPane();
            };
        }
        if (!action) return;
        event.preventDefault();
        event.stopPropagation();
        action();
    },true);
}
