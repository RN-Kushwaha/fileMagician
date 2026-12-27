/** Bind controls within the Settings drawer and Server page. */
import { CalendarRange, Copy, createIcons, Info, RotateCcw, Search } from 'lucide';
import { startSidebarResize } from './sidebarResize.js';
import { showPanel, hidePanel } from './panels.js';
import { copyText } from './clipboard.js';
import { dateTimeLabel } from './datetime.js';
import { routeUrl, settingsSectionFromUrl, withSettingsState } from './routes.js';

export async function mountSystemView(layout, openFile, signal) {
    createIcons({root:layout, icons:{CalendarRange, Copy, Info, RotateCcw, Search}});
    const sidebar = layout.querySelector('.systemNav');
    if (sidebar.nextElementSibling?.matches('.sidebarGrip')) startSidebarResize(sidebar, signal);
    if (matchMedia('(max-width: 720px)').matches) {
        sidebar.querySelector('[aria-current="page"]')?.scrollIntoView({block:'nearest', inline:'nearest', behavior:'instant'});
    }

    const copy = layout.querySelector('#copyBuildInfo');
    if (copy) copy.onclick = () => {
        const {version, buildId, verification} = copy.dataset;
        copyText(['fileMagician version: ' + version, 'Build ID: ' + buildId, 'Verification: ' + verification].join('\n'), 'Build information copied.');
    };
    const time = layout.querySelector('#serverTime');
    if (time) dateTimeLabel(time, time.dataset.serverTime, '', ' ' + time.dataset.serverZone, time.dataset.serverZone);

    if (layout.querySelector('#activity')) {
        const {startActivity} = await import('../../Modules/Activity/Scripts/activity.js');
        if (!signal?.aborted) return startActivity(openFile, signal);
    } else if (layout.querySelector('#settings')) {
        const {startSettings} = await import('../../Modules/Settings/Scripts/settings.js');
        if (!signal?.aborted) startSettings(signal);
    }
}

/** Open the Settings drawer from any shared titlebar. */
export function startSettingsDrawer() {
    const settingsDrawer = document.getElementById('settingsDrawer');
    const settingsContent = document.getElementById('settingsDrawerContent');
    const settingsTitle = document.getElementById('settingsDrawerTitle');
    const settingsLink = document.getElementById('settingsHandler');
    let settingsRequest;
    let selectedSection;

    function updateBackupLinks(content) {
        const reauth = content.querySelector('[data-backup-reauth]');
        if (reauth) {
            const target = withSettingsState(location.href, 'backup');
            reauth.href = routeUrl('login', {reauth:'1', back:target.pathname + target.search});
        }
    }

    function replaceSettingsState(section) {
        if (settingsSectionFromUrl() !== section) history.replaceState(history.state, '', withSettingsState(location.href, section));
    }

    async function loadSettings(section) {
        selectedSection = section;
        settingsRequest?.abort();
        const controller = settingsRequest = new AbortController();
        const {signal} = controller;
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        status.textContent = 'Loading settings…';
        settingsContent.replaceChildren(status);
        settingsContent.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(routeUrl('settings', {section}), {
                mode:'same-origin', signal, headers:{'X-FileMagician-View':'workspace'}
            });
            if (response.redirected || response.headers.get('X-FileMagician-View') !== 'workspace') {
                throw new Error(response.redirected ? 'Session expired. Sign in again.' : 'Could not load settings.');
            }
            const template = document.createElement('template');
            template.innerHTML = await response.text();
            const layout = template.content.querySelector('.systemLayout[data-page-title]');
            if (signal.aborted || !settingsDrawer.hasAttribute('open')) return;
            if (!layout) throw new Error('Could not load settings.');
            selectedSection = layout.dataset.settingsSection;
            replaceSettingsState(selectedSection);
            for (const link of layout.querySelectorAll('[data-settings]')) {
                link.href = withSettingsState(location.href, link.dataset.settings);
            }
            updateBackupLinks(layout);
            settingsContent.replaceChildren(layout);
            settingsTitle.textContent = layout.dataset.pageTitle;
            document.dispatchEvent(new Event('systemviewready'));
            await mountSystemView(layout, undefined, signal);
        } catch (error) {
            if (signal.aborted || !settingsDrawer.hasAttribute('open')) return;
            status.textContent = error.message;
            settingsContent.replaceChildren(status);
        } finally {
            if (!signal.aborted) settingsContent.removeAttribute('aria-busy');
        }
    }

    function isPlainClick(event) {
        return !event.defaultPrevented && !event.button && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
    }

    function openSettings(section, opener) {
        const trigger = opener ?? settingsLink;
        settingsLink.setAttribute('aria-expanded', 'true');
        settingsTitle.textContent = 'Settings';
        showPanel(settingsDrawer, trigger);
        replaceSettingsState(section);
        loadSettings(section);
    }

    function restoreSettingsFromUrl() {
        const section = settingsSectionFromUrl();
        if (section === null) hidePanel(settingsDrawer);
        else if (!settingsDrawer.hasAttribute('open')) openSettings(section);
        else if (selectedSection !== section) loadSettings(section);
    }

    settingsLink.addEventListener('click', () => {
        if (settingsDrawer.hasAttribute('open')) hidePanel(settingsDrawer);
        else openSettings('editor');
    });
    document.querySelector('[data-open-backup-codes]')?.addEventListener('click', event => {
        if (!isPlainClick(event)) return;
        event.preventDefault();
        event.currentTarget.closest(':popover-open')?.hidePopover();
        if (!settingsDrawer.hasAttribute('open')) openSettings('backup', document.getElementById('profileButton'));
        else {
            replaceSettingsState('backup');
            loadSettings('backup');
        }
    });
    settingsContent.addEventListener('click', event => {
        const link = event.target.closest('[data-settings]');
        if (!link || !isPlainClick(event)) return;
        event.preventDefault();
        replaceSettingsState(link.dataset.settings);
        loadSettings(link.dataset.settings);
    });
    settingsContent.addEventListener('submit', async event => {
        const form = event.target;
        if (event.defaultPrevented || !form.matches('[data-backup-form]')) return;
        event.preventDefault();
        const submit = form.querySelector('[data-backup-submit]');
        if (submit.disabled) return;
        submit.disabled = true;
        const status = form.querySelector('[data-backup-error]');
        status.hidden = true;
        try {
            const response = await fetch(form.getAttribute('action'), {
                method:'POST', mode:'same-origin', body:new URLSearchParams(new FormData(form)),
                headers:{'X-FileMagician-View':'backup-codes'}
            });
            if (response.redirected) throw new Error('Session expired. Sign in again.');
            if (response.headers.get('X-FileMagician-View') !== 'backup-codes') throw new Error('Could not update backup codes.');
            const template = document.createElement('template');
            template.innerHTML = await response.text();
            const content = template.content.querySelector('[data-backup-content]');
            if (!content) throw new Error('Could not load backup codes.');
            if (!form.isConnected) return;
            updateBackupLinks(content);
            form.closest('[data-backup-content]').replaceWith(content);
            content.querySelector('[tabindex="-1"]')?.focus();
        } catch (error) {
            status.textContent = error.message;
            status.hidden = false;
        } finally {
            submit.disabled = false;
        }
    });
    settingsDrawer.addEventListener('cancel', event => {
        if (settingsContent.querySelector('#shortcutSettings')?.dataset.recording === 'true') event.preventDefault();
    });
    settingsDrawer.addEventListener('closing', () => {
        settingsRequest?.abort();
        settingsLink.setAttribute('aria-expanded', 'false');
        settingsContent.removeAttribute('aria-busy');
        replaceSettingsState(null);
    });
    settingsDrawer.addEventListener('close', () => settingsContent.replaceChildren());
    window.addEventListener('popstate', restoreSettingsFromUrl);
    restoreSettingsFromUrl();
    return settingsDrawer;
}
