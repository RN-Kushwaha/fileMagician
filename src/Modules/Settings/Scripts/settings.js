/** Bind browser preferences and keep code editor settings synchronized through SQLite. */
import '../../../Shared/Scripts/backupCodes.js';
import { dailyUpdatesEnabled, dailyUpdatesKey, preference, setPreference, writeLocalPreference } from '../../../Shared/Scripts/preferences.js';
import { fail, notify, request } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { startStorage } from './storage.js';
import { startWorkspacePicker } from './workspace-picker.js';
import { editorPreferences } from '../../Editor/Scripts/editor-preferences.js';
import { datePresets, formatDateTime } from '../../../Shared/Scripts/datetime.js';
import { shortcutActions, shortcutFromEvent, binding, bindingLabels, setBinding, resetBinding, resetAllBindings, bindingConflict, shortcutLabel, shortcutWarning } from '../../../Shared/Scripts/keybindings.js';

export function startSettings(signal) {
    const panel = document.getElementById('settings');
    const backups = panel.querySelector('#databaseBackups');
    if (backups) import('../../Database/Scripts/backups.js').then(({startBackups})=>startBackups(backups,signal)).catch(fail);
    const daily = panel.querySelector('#dailyUpdates');
    if (daily) {
        daily.checked = dailyUpdatesEnabled();
        daily.onchange = () => {
            if (!setPreference(dailyUpdatesKey(), daily.checked ? '1' : '0')) {
                daily.checked = !daily.checked;
                notify('Browser storage is unavailable. This setting could not be saved.', 'warning');
            }
        };
    }
    if (panel.querySelector('#databaseStorage')) startStorage(panel, signal);
    const server = JSON.parse(panel.dataset.editorPreferences);
    const workspaceForm = panel.querySelector('#workspaceSettings');
    if (workspaceForm) {
        startWorkspacePicker(workspaceForm.querySelector('[data-workspace-picker]'));
        const status = workspaceForm.querySelector('#workspaceSettingsStatus');
        workspaceForm.onsubmit = async event => {
            if (event.defaultPrevented) return;
            event.preventDefault();
            status.hidden = false;
            if (document.querySelector('.tab.unsaved, .officeDraft.dirty, .studio[data-unsaved], #progress:not([hidden])')) {
                status.textContent = 'Save your edits and finish any upload before switching folders.';
                return;
            }
            const values = new FormData(workspaceForm);
            const fields = workspaceForm.querySelectorAll(':is(button, input, select):enabled');
            fields.forEach(field => { field.disabled = true; });
            status.textContent = 'Switching workspace…';
            try {
                const result = await request(routeUrl('settings'), values);
                location.replace(result.location);
            } catch (error) {
                status.textContent = error.message;
                fields.forEach(field => { field.disabled = false; });
            }
        };
        workspaceForm.inert = false;
    }
    if (panel.querySelector('[data-settings-panel=editor]')) {
        for (const [key, value] of Object.entries(editorPreferences(server))) {
            const input = document.getElementById(key);
            if (input.type === 'checkbox') input.checked = value;
            else input.value = value;
            input.addEventListener('change', () => {
                if (!input.value || !input.checkValidity()) return;
                const next = input.type === 'checkbox' ? input.checked : input.value;
                try { writeLocalPreference('editor.' + key, next); }
                catch { if (!server) notify('Browser storage is unavailable. This setting could not be saved.', 'warning'); }
                if (server) request(routeUrl('activity'), {action:'preference', id:key, value:next}, {keepalive:true}).catch(fail);
            });
        }
    }
    for (const input of panel.querySelectorAll('[data-pref]')) {
        const fallback = input.type === 'checkbox' ? String(input.checked) : input.value;
        const saved = preference(input.dataset.pref, fallback);
        if (input.type === 'checkbox') input.checked = saved === 'true';
        else { input.value = saved; if (!input.value) input.value = fallback; }
        input.addEventListener('change', () => {
            if (!setPreference(input.dataset.pref, input.type === 'checkbox' ? input.checked : input.value)) {
                notify('Browser storage is unavailable. This setting could not be saved.', 'warning');
            }
        });
    }
    for (const input of panel.querySelectorAll('[data-folder-preference]')) {
        const key = input.dataset.folderPreference;
        const checkbox = input.type === 'checkbox';
        const fallback = input.value;
        try {
            const saved = localStorage.getItem(key);
            if (checkbox) input.checked = saved === 'true';
            else {
                input.value = saved ?? fallback;
                if (!input.value) input.value = fallback;
            }
        } catch { /* Use the form defaults. */ }
        input.onchange = () => {
            try { writeLocalPreference(key, checkbox ? input.checked : input.value); }
            catch { notify('Browser storage is unavailable. This setting could not be saved.', 'warning'); }
        };
    }
    const example = document.getElementById('dateTimeExample');
    if (example) {
        const date = document.getElementById('dateFormat'), time = document.getElementById('timeFormat');
        const sample = new Date(2024, 10, 22, 16, 7, 8).getTime() / 1000;
        const updateExample = () => {
            const selected = date.value;
            for (const preset of datePresets) {
                const option = [...date.options].find(item => item.value === preset.value);
                if (option) option.textContent = preset.label + ' — ' + formatDateTime(sample, undefined, {dateFormat:preset.value, timeFormat:time.value});
            }
            date.value = selected;
            example.textContent = formatDateTime(Date.now() / 1000, undefined, {dateFormat:date.value, timeFormat:time.value});
        };
        date.addEventListener('change', updateExample);
        time.addEventListener('change', updateExample);
        updateExample();
    }
    const shortcutPanel = document.getElementById('shortcutSettings');
    if (shortcutPanel) {
        const message = document.getElementById('shortcutMessage');
        const filter = document.getElementById('shortcutFilter');
        const categories = [...panel.querySelectorAll('[data-shortcut-scope]')];
        const help = document.getElementById('shortcutHelp');
        let scope = 'all';
        let recording;
        const announce = text => { message.textContent = text; };
        function render(focusLabel) {
            shortcutPanel.replaceChildren();
            let previousScope = '';
            const term = filter.value.trim().toLowerCase();
            const visible = shortcutActions.filter(item => (scope === 'all' || item.scope === scope) &&
                (!term || item.label.toLowerCase().includes(term) || item.scope.includes(term)));
            for (const action of visible) {
                if (action.scope !== previousScope) {
                    previousScope = action.scope;
                    const heading = document.createElement('h3');
                    heading.className = 'shortcutGroup';
                    heading.textContent = ({workspace:'Workspace', editor:'Code editor', image:'Image editor'})[action.scope];
                    shortcutPanel.append(heading);
                }
                const row = document.createElement('div'); row.className = 'shortcutRow';
                const label = document.createElement('span'); label.textContent = action.label;
                const current = document.createElement('kbd'); current.textContent = bindingLabels(action.id);
                const warning = shortcutWarning(binding(action.id));
                if (warning) {
                    const indicator = document.createElement('span');
                    indicator.className = 'shortcutWarning'; indicator.textContent = ' ⚠';
                    indicator.title = warning; indicator.setAttribute('aria-label', warning);
                    label.append(indicator);
                }
                const change = document.createElement('button'); change.type = 'button'; change.textContent = 'Change';
                change.setAttribute('aria-label', 'Change shortcut for ' + action.label);
                change.title = 'Change shortcut';
                const disable = document.createElement('button'); disable.type = 'button'; disable.textContent = 'Disable';
                disable.setAttribute('aria-label', 'Disable shortcut for ' + action.label);
                disable.title = 'Disable shortcut';
                const reset = document.createElement('button'); reset.type = 'button'; reset.textContent = 'Reset';
                reset.setAttribute('aria-label', 'Reset shortcut for ' + action.label);
                reset.title = 'Reset to default';
                change.onclick = () => {
                    if (recording) recording();
                    shortcutPanel.dataset.recording = 'true';
                    change.textContent = 'Press keys…';
                    change.setAttribute('aria-label', 'Press shortcut for ' + action.label);
                    announce('Press a key combination for ' + action.label + '. Press Escape to cancel.');
                    const capture = event => {
                        if (event.key === 'Tab') { recording(); announce('Shortcut change cancelled.'); return; }
                        event.preventDefault(); event.stopPropagation(); event.stopImmediatePropagation();
                        if (event.key === 'Escape') { recording(); announce('Shortcut change cancelled.'); return; }
                        const value = shortcutFromEvent(event);
                        if (!value) return;
                        if (!event.ctrlKey && !event.metaKey && !event.altKey && !/^F(?:[1-9]|1[0-9]|2[0-4])$/.test(event.code) && action.scope !== 'image') {
                            announce('Use Ctrl, Cmd or Alt with a key, or choose a function key.'); return;
                        }
                        const conflict = bindingConflict(action.id, value);
                        if (conflict) { announce(shortcutLabel(value) + ' is already assigned to ' + conflict.label + '.'); return; }
                        if (!setBinding(action.id, value)) { announce('Browser storage is unavailable; the shortcut was not saved.'); return; }
                        recording(); render('Change shortcut for ' + action.label);
                        announce(action.label + ' set to ' + shortcutLabel(value) + '. ' + (shortcutWarning(value) || 'Browser-reserved shortcuts may not work.'));
                    };
                    recording = () => { document.removeEventListener('keydown', capture, true); recording = null; delete shortcutPanel.dataset.recording; change.textContent = 'Change'; change.setAttribute('aria-label', 'Change shortcut for ' + action.label); };
                    document.addEventListener('keydown', capture, {capture:true, signal});
                };
                change.onblur = () => { if (recording) { recording(); announce('Shortcut change cancelled.'); } };
                disable.onclick = () => { if (recording) recording(); if (setBinding(action.id, '')) { render('Disable shortcut for ' + action.label); announce(action.label + ' disabled.'); } else announce('Browser storage is unavailable; the shortcut was not saved.'); };
                reset.onclick = () => { if (recording) recording(); const conflict = bindingConflict(action.id, action.default); if (conflict) { announce('Default shortcut is already assigned to ' + conflict.label + '.'); return; } if (resetBinding(action.id)) { render('Reset shortcut for ' + action.label); announce(action.label + ' reset.'); } else announce('Browser storage is unavailable; the shortcut was not saved.'); };
                row.append(label, current, change, disable, reset); shortcutPanel.append(row);
            }
            if (!visible.length) {
                const empty = document.createElement('p'); empty.className = 'shortcutEmpty';
                empty.textContent = 'No shortcuts match your search in this category.';
                shortcutPanel.append(empty);
            }
            if (focusLabel) [...shortcutPanel.querySelectorAll('button')].find(button => button.getAttribute('aria-label') === focusLabel)?.focus();
        }
        function selectCategory(tab, focus = false) {
            if (recording) recording();
            scope = tab.dataset.shortcutScope;
            for (const item of categories) {
                const selected = item === tab;
                item.setAttribute('aria-selected', String(selected));
                item.tabIndex = selected ? 0 : -1;
            }
            shortcutPanel.setAttribute('aria-labelledby', tab.id);
            render();
            if (focus) tab.focus();
        }
        for (const [index, tab] of categories.entries()) {
            tab.onclick = () => selectCategory(tab);
            tab.onkeydown = event => {
                if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
                event.preventDefault();
                const next = event.key === 'Home' ? 0 : event.key === 'End' ? categories.length - 1 :
                    (index + (event.key === 'ArrowRight' ? 1 : -1) + categories.length) % categories.length;
                selectCategory(categories[next], true);
            };
        }
        help.onclick = () => help.setAttribute('aria-expanded', String(help.getAttribute('aria-expanded') !== 'true'));
        help.onkeydown = event => { if (event.key === 'Escape') help.setAttribute('aria-expanded', 'false'); };
        document.addEventListener('pointerdown', event => {
            if (!event.target.closest('.shortcutHelp')) help.setAttribute('aria-expanded', 'false');
        }, {signal});
        document.getElementById('shortcutResetAll').onclick = () => {
            if (recording) recording();
            if (resetAllBindings()) { render(); announce('All shortcuts reset.'); }
            else announce('Browser storage is unavailable; shortcuts could not be reset.');
        };
        filter.addEventListener('input', () => { if (recording) recording(); render(); });
        window.addEventListener('storage', event => { if ((event.key === 'fileMagician.keybindings' || event.key === null) && event.isTrusted) render(); }, {signal});
        render();
    }
    panel.dataset.ready = 'true';
}
