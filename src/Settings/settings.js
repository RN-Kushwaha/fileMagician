/** Bind browser preferences and keep code editor settings synchronized through SQLite. */
import { preference, setPreference } from '../Shared/preferences.js';
import { fail, notify, request } from '../Shared/api.js';
import { routeUrl } from '../Shared/routes.js';
import { editorPreferences } from '../Editor/editor-preferences.js';
import { datePresets, formatDateTime } from '../Shared/datetime.js';

export function startSettings() {
    const panel = document.getElementById('settings');
    const server = JSON.parse(panel.dataset.editorPreferences);
    if (panel.querySelector('[data-settings-panel=editor]')) {
        for (const [key, value] of Object.entries(editorPreferences(server))) {
            const input = document.getElementById(key);
            if (input.type === 'checkbox') input.checked = value;
            else input.value = value;
            input.addEventListener('change', () => {
                if (!input.value || !input.checkValidity()) return;
                const next = input.type === 'checkbox' ? input.checked : input.value;
                try { localStorage.setItem('editor.' + key, String(next)); }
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
            try { localStorage.setItem(key, checkbox ? String(input.checked) : input.value); }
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
    panel.dataset.ready = 'true';
}
