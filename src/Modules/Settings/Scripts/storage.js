import { request } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { formatDateTime } from '../../../Shared/Scripts/datetime.js';
import { decide } from '../../../Shared/Scripts/panels.js';

const policy = {
    system:'Applies across the installation. Sign-in events use their own limit, including failed attempts. At most 50,000 events are retained.',
    users:'Use 0 to keep the last 100 recent files per workspace without an age limit. Cleanup preserves bookmarks, files and recovery history.',
    mail:'Use 0 to keep submissions indefinitely. Cleanup removes old read submissions and their conversations, skipping drafts and pending or uncertain deliveries. Subscribers and consent records are preserved.',
};
const labels = {errorDays:'Errors',loginDays:'Sign-ins',recentDays:'Recent files',captureDays:'Captured tests',submissionDays:'Read submissions'};
const confirmation = {
    cleanup:'Permanently remove expired records using the saved retention settings?',
    compact:'Compaction needs extra disk space and may briefly block writes. Continue?',
};
function size(bytes) {
    const unit = Math.min(4, Math.floor(Math.log2(Math.max(1,bytes)) / 10));
    return Number((bytes / 1024 ** unit).toFixed(1)) + ' ' + ['B','KiB','MiB','GiB','TiB'][unit];
}

export function startStorage(panel, signal) {
    const find = selector => panel.querySelector(selector);
    const source = find('#storageSource');
    const database = source.elements.database;
    const folder = source.elements.folder;
    const report = find('#storageReport');
    const message = find('#storageMessage');
    const retention = find('#storageRetention');
    let busy = false;

    function render(data) {
        const role = database.value;
        find('#databaseName').textContent = data.file;
        find('#databaseSize').textContent = size(data.bytes);
        find('#databaseSpace').textContent = size(data.free) + ' reusable · Schema ' + data.version;
        find('#storageReport th:last-child').textContent = data.estimated ? 'Est. data' : 'Space';
        find('#storageReport tbody').replaceChildren(...data.groups.map(group => {
            const row = document.createElement('tr');
            for (const value of [group.name,group.count.toLocaleString(),size(group.bytes)]) {
                row.insertCell().textContent = value;
            }
            return row;
        }));
        find('.retentionFields').replaceChildren(...Object.entries(data.days).map(([key,value]) => {
            const label = document.createElement('label');
            label.textContent = labels[key] || (role === 'system' ? 'Activity' : 'Finished mail');
            const optional = key === 'recentDays' || key === 'submissionDays';
            const input = document.createElement('input');
            Object.assign(input,{type:'number',name:key,value,min:optional ? 0 : 1,max:optional ? 3650 : 365,required:true});
            label.append(input);
            return label;
        }));
        find('#storagePolicy').textContent = policy[role];
        find('#storageLast').textContent = data.last ? 'Last cleanup · ' + formatDateTime(data.last) : 'No cleanup recorded yet.';
        for (const control of report.querySelectorAll('input,button')) control.disabled = !data.writable;
        message.textContent = data.writable ? data.notice : 'This project is read-only.';
        report.hidden = false;
    }

    async function run(action, trigger) {
        if (busy) return;
        if (confirmation[action] && !await decide(confirmation[action],trigger.textContent,trigger)) return;
        if (signal?.aborted || busy) return;
        const query = {section:'storage',database:database.value};
        if (database.value === 'mail') query.folder = folder.value.trim();
        const data = action === 'retention' ? Object.fromEntries(new FormData(retention)) : {};
        busy = true;
        source.inert = report.inert = true;
        message.textContent = action ? 'Working…' : 'Loading database usage…';
        try {
            const result = await request(routeUrl('settings',query), action ? {action,...data} : null, {signal});
            if (!signal?.aborted) render(result);
        } catch (error) {
            if (!signal?.aborted) message.textContent = error.message;
        } finally {
            busy = source.inert = report.inert = false;
            if (!signal?.aborted && trigger?.isConnected) trigger.focus({preventScroll:true});
        }
    }
    source.onsubmit = event => { event.preventDefault(); run(null,event.submitter); };
    database.onchange = () => {
        folder.parentElement.hidden = database.value !== 'mail';
        report.hidden = true;
        run(null,database);
    };
    folder.oninput = () => {
        report.hidden = true;
        message.textContent = 'Choose Refresh to inspect this site.';
    };
    retention.onsubmit = event => { event.preventDefault(); run('retention',event.submitter); };
    for (const button of report.querySelectorAll('[data-operation]')) button.onclick = () => run(button.dataset.operation,button);
    const timezone = find('#storageTimezone');
    if (timezone) timezone.onsubmit = async event => {
        event.preventDefault();
        const status = find('#timezoneMessage');
        timezone.inert = true;
        try {
            const result = await request(routeUrl('settings',{section:'storage'}),
                {action:'timezone',timezone:timezone.elements.timezone.value}, {signal});
            if (!signal?.aborted) status.textContent = result.notice;
        } catch (error) {
            if (!signal?.aborted) status.textContent = error.message;
        } finally {
            timezone.inert = false;
            if (!signal?.aborted) event.submitter?.focus();
        }
    };
    if (database.options[0].disabled) {
        database.value = 'mail';
        folder.parentElement.hidden = false;
    } else run();
}
