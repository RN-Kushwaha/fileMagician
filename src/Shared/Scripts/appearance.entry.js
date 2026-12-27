/**
 * Use the same color preferences on every page, including other open tabs.
 * Keep color names on an allowlist and leave the editor theme independently configurable.
 */
import { createElement, Sun, Moon, Palette, Check, Save, Download, Undo2, Redo2, PanelRight,
    Eye, EyeOff, FolderClosed, FileText, CodeXml, ShieldCheck, Mail, LockKeyhole, GitFork,
    ArrowRight, X } from 'lucide';
import { animatePopovers } from './overlay-motion.js';
import { startWorkspacePicker } from '../../Modules/Settings/Scripts/workspace-picker.js';
import { copyText } from './clipboard.js';
import { downloadCopy } from './download.js';

animatePopovers();
const initialPicker = document.querySelector('[data-workspace-picker=setup], [data-workspace-picker=project]');
if (initialPicker) startWorkspacePicker(initialPicker);

const backupConfirmation = document.querySelector('[data-backup-confirm]');
const backupContinue = document.querySelector('[data-backup-continue]');
const backupSaved = backupConfirmation?.querySelector('input');
let backupExported = false;
function updateBackupContinue() {
    if (backupContinue) backupContinue.disabled = !backupExported || !backupSaved.checked;
}
if (backupConfirmation && backupContinue) {
    backupConfirmation.hidden = backupContinue.hidden = false;
    updateBackupContinue();
    backupSaved.onchange = updateBackupContinue;
    backupContinue.onclick = () => {
        if (!backupContinue.disabled) location.assign(backupContinue.dataset.backupContinue);
    };
}

document.querySelector('.backupCodesPage [data-backup-tools]')?.removeAttribute('hidden');
document.addEventListener('click', async event => {
    const button = event.target.closest('[data-backup-copy], [data-backup-download]');
    if (!button) return;
    const section = button.closest('[data-backup-content]');
    const field = section.querySelector('#setupBackupCodes');
    const status = section.querySelector('[data-backup-status]');
    if (button.hasAttribute('data-backup-copy')) {
        if (!await copyText(field.value)) {
            field.select();
            status.textContent = 'Clipboard unavailable. Download the text file to continue.';
            return;
        }
        status.textContent = 'Backup codes copied.';
    } else {
        downloadCopy('fileMagician-backup-codes.txt', new Blob([field.value + '\n'], {type:'text/plain;charset=utf-8'}));
        status.textContent = 'Download started.';
    }
    if (section.contains(backupContinue)) {
        backupExported = true;
        updateBackupContinue();
    }
});

const root = document.documentElement;
const byId = id => document.getElementById(id);
const mode = byId('modeSwitch');
const palette = byId('skinSwitch');
const menu = byId('skinMenu');
const colors = getComputedStyle(root).getPropertyValue('--skins').split(',').map(name => name.trim()).filter(Boolean);
const key = 'fileMagician.appearance';
const icon = shape => createElement(shape,{'aria-hidden':'true'});
function addSwatches(swatches) {
    if (!swatches || swatches.childElementCount) return;
    for (const color of colors) {
        const button = document.createElement('button');
        button.title = color[0].toUpperCase() + color.slice(1);
        button.type = 'button';
        button.dataset.skin = color;
        button.setAttribute('aria-label',button.title);
        button.onclick = () => { apply(root.dataset.mode,color,true); menu?.hidePopover(); };
        swatches.append(button);
    }
}
addSwatches(byId('swatches'));
function bindAppearanceSettings() {
    const select = byId('appearanceMode');
    if (!select) return;
    addSwatches(byId('appearanceSwatches'));
    select.value = root.dataset.mode;
    select.onchange = () => apply(select.value, root.dataset.skin, true);
    updateSwatches();
}
function updateSwatches() {
    for (const button of document.querySelectorAll('#swatches [data-skin], #appearanceSwatches [data-skin]')) {
        const selected = button.dataset.skin === root.dataset.skin;
        button.setAttribute('aria-pressed',String(selected));
        button.replaceChildren(...(selected ? [icon(Check)] : []));
    }
}
function apply(value, skin, persist = false) {
    const dark = value === 'dark';
    root.dataset.mode = dark ? 'dark' : 'light';
    root.dataset.skin = colors.includes(skin) ? skin : 'purple';
    const modeSelect = byId('appearanceMode');
    if (modeSelect) modeSelect.value = root.dataset.mode;
    if (mode) {
        const action = dark ? 'Switch to light mode' : 'Switch to dark mode';
        mode.setAttribute('aria-label', action);
        if (mode.closest('.profileAppearance')) {
            const current = document.createElement('span');
            current.className = 'profileMode';
            current.append(icon(dark ? Moon : Sun), dark ? 'Dark' : 'Light');
            mode.removeAttribute('title');
            mode.replaceChildren('Theme', current);
        } else {
            mode.title = action;
            mode.replaceChildren(icon(dark ? Sun : Moon), menu ? '' : action);
        }
    }
    palette?.replaceChildren(icon(Palette));
    updateSwatches();
    if (persist) {
        try { localStorage.setItem(key,JSON.stringify({mode:root.dataset.mode,skin:root.dataset.skin})); }
        catch { /* The current page can still use the user's selection. */ }
    }
    window.dispatchEvent(new Event('appearancechange'));
}
function load() {
    let saved;
    try { saved = JSON.parse(localStorage.getItem(key)); } catch { /* Use defaults. */ }
    apply(saved?.mode,saved?.skin);
}
window.addEventListener('storage',event => { if (event.key === key || !event.key) load(); });
document.addEventListener('systemviewready', bindAppearanceSettings);
if (mode) mode.onclick = () => apply(root.dataset.mode === 'dark' ? 'light' : 'dark',root.dataset.skin,true);
menu?.addEventListener('beforetoggle',event => {
    if (event.newState !== 'open') return;
    const box = palette.getBoundingClientRect();
    menu.style.top = box.bottom + 6 + 'px';
    menu.style.right = Math.max(8,innerWidth-box.right) + 'px';
});
load();
bindAppearanceSettings();

// Use familiar toolbar symbols. Keep accessible names and hover labels, and
// leave text on form submissions and actions whose meaning needs context.
function useIcon(button, shape, description) {
    if (!button) return;
    const name = description || button.getAttribute('aria-label') || button.textContent.trim();
    button.setAttribute('aria-label',name);
    button.title = name;
    button.replaceChildren(icon(shape));
}
const actions = {
    undo:Undo2, redo:Redo2, saveImage:Save,
    hideTools:X, hideInspector:X, toggleInspector:PanelRight,
};
for (const [id,shape] of Object.entries(actions)) useIcon(byId(id),shape);
useIcon(byId('download'),Download,'Download PNG');

const authIcons = {folder:FolderClosed, file:FileText, code:CodeXml, shield:ShieldCheck,
    mail:Mail, lock:LockKeyhole, arrow:ArrowRight, github:GitFork};
for (const placeholder of document.querySelectorAll('[data-auth-icon]')) {
    placeholder.replaceWith(icon(authIcons[placeholder.dataset.authIcon]));
}
for (const toggle of document.querySelectorAll('[data-show-password]')) {
    const field = byId(toggle.dataset.showPassword);
    const label = toggle.getAttribute('aria-label').slice(5);
    toggle.hidden = false;
    toggle.replaceChildren(icon(Eye));
    toggle.onclick = () => {
        const showing = field.type === 'password';
        field.type = showing ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(showing));
        toggle.setAttribute('aria-label', (showing ? 'Hide ' : 'Show ') + label);
        toggle.replaceChildren(icon(showing ? EyeOff : Eye));
    };
}
