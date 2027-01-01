import { byId, request } from './api.js';
import { dateTimeLabel } from './datetime.js';
import { dailyUpdatesEnabled, dailyUpdatesKey } from './preferences.js';
import { routeUrl } from './routes.js';

export function startUpdates() {
    const button = byId('updateButton');
    const panel = byId('updatePanel');
    const check = byId('checkUpdates');
    const install = byId('installUpdate');
    const login = byId('updateLogin');
    const state = byId('updateState');
    const result = byId('updateResult');
    const notice = byId('updateNotice');
    const time = byId('updateTime');
    const actions = byId('updateActions');
    const download = byId('updateDownload');
    const guide = byId('updateGuide');
    const release = byId('updateRelease');
    const releases = release.href;
    const repository = new URL('.', releases).href;
    let status = JSON.parse(panel.dataset.updates);
    let confirmation;

    function display({tag, checkedAt, available, included, failed, cached, hasZip, installable}) {
        const version = tag && 'v' + tag.replace(/^v/, '');
        const title = available ? 'Update available · ' + version : 'Check for updates';
        button.title = title;
        button.setAttribute('aria-label', title);
        byId('updateDot').toggleAttribute('hidden', !available);
        result.textContent = available ? title : !tag || failed ? ''
            : included ? 'Already includes ' + version
            : available === false ? 'No newer release found.' : 'Latest release · ' + version;
        time.hidden = !tag;
        if (tag) dateTimeLabel(time, checkedAt, failed ? 'Last success · ' : cached ? 'Cached · ' : 'Checked · ');

        const path = encodeURIComponent(tag);
        const offerRelease = Boolean(tag) && !failed && available === true;
        const canInstall = offerRelease && hasZip && installable === true;
        const manual = offerRelease && !canInstall;
        release.hidden = false;
        release.href = tag && !failed ? releases + '/tag/' + path : releases;
        release.classList.toggle('primary', manual && !hasZip);
        release.textContent = !tag || failed ? 'All releases ↗' : canInstall ? 'Notes ↗'
            : manual && !hasZip ? 'View release ↗' : 'Release notes ↗';
        actions.hidden = !manual || !hasZip;
        if (!actions.hidden) {
            download.href = releases + '/download/' + path + '/fileMagician.zip';
            guide.href = repository + 'blob/' + path + '/DEPLOY.md#backup-and-upgrade';
        }

        install.hidden = !canInstall;
        login.hidden = true;
        check.classList.toggle('primary', !offerRelease);
        check.textContent = failed ? 'Retry' : canInstall ? 'Check' : manual ? 'Check again' : 'Check for updates';
        if (failed) notice.textContent = 'Check failed. Retry in a few minutes or browse releases.';
        else if (available === false) notice.textContent = 'No action needed.';
        else if (manual && !hasZip) notice.textContent = 'No ZIP listed. Check the release page.';
        else if (tag && available === null) notice.textContent = 'Cannot compare this build with the release.';
        else if (canInstall) notice.textContent = 'Your server backs up and updates the app.';
        else notice.textContent = '';
    }

    async function refresh() {
        if (check.disabled) return;
        clearTimeout(confirmation);
        check.disabled = true;
        check.setAttribute('aria-busy', 'true');
        check.textContent = 'Checking…';
        state.textContent = '';
        result.textContent = 'Checking for updates…';
        notice.textContent = '';
        actions.hidden = install.hidden = login.hidden = release.hidden = time.hidden = true;
        try {
            const response = await request(routeUrl('updates'), {}, {signal:AbortSignal.timeout(10000)});
            if (typeof response.failed !== 'boolean' || (!response.failed && !response.tag)) {
                throw new Error('Invalid update response.');
            }
            display(response);
            status = response;
            if (!status.failed) {
                state.textContent = '✓ Checked';
                confirmation = setTimeout(() => { state.textContent = ''; }, 4000);
            }
        } catch {
            display({...status, failed:true});
            notice.textContent = 'Could not check for updates. Try again later.';
        } finally {
            check.disabled = false;
            check.removeAttribute('aria-busy');
        }
    }

    install.onclick = async () => {
        if (check.disabled || install.hidden || !status.installable) return;
        clearTimeout(confirmation);
        check.disabled = install.disabled = true;
        install.setAttribute('aria-busy', 'true');
        install.textContent = 'Installing…';
        state.textContent = '';
        notice.textContent = 'Your server is downloading, verifying and installing the update…';
        try {
            const reply = await request(routeUrl('updates'), {action:'install', tag:status.tag}, {signal:AbortSignal.timeout(110000)});
            if (reply.installed !== status.tag) throw new Error();
            install.hidden = check.hidden = actions.hidden = time.hidden = true;
            byId('installedBuild').hidden = true;
            byId('updateDot').toggleAttribute('hidden', true);
            button.title = 'Update installed';
            button.setAttribute('aria-label', button.title);
            result.textContent = 'Installed ' + reply.installed;
            notice.textContent = 'Backup saved. Save open work, then reload to use the new version.';
            const reload = document.createElement('button');
            reload.type = 'button';
            reload.className = 'primary compactButton';
            reload.textContent = 'Reload';
            reload.onclick = () => location.reload();
            check.after(reload);
        } catch (error) {
            check.disabled = false;
            install.hidden = true;
            if (error.status === 428) {
                login.href = routeUrl('login', {reauth:'1', back:location.pathname + location.search});
                login.hidden = false;
            }
            notice.textContent = error.status ? error.message : 'Connection lost. Reload to verify the installed version.';
        } finally {
            install.disabled = false;
            install.textContent = 'Install update';
            install.removeAttribute('aria-busy');
        }
    };
    check.onclick = refresh;
    display(status);
    if (status.due && dailyUpdatesEnabled()) void refresh();
    window.addEventListener('storage', event => {
        if (event.key === 'fileMagician.' + dailyUpdatesKey() && event.newValue === '1' && status.due) void refresh();
    });
}
