import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { byId, fail, notify, request } from '../../../Shared/Scripts/api.js';
import { decide } from '../../../Shared/Scripts/panels.js';
import { showSkeleton } from '../../../Shared/Scripts/loading.js';

import { shortcutKey, browseShortcuts, changeShortcut } from './shortcuts.js';
import { createElement, ChevronUp, ChevronDown, ChevronLeft, ChevronRight, Columns3, X, GitCompareArrows, ArchiveRestore, Trash2, FolderOpen, Bookmark, BookmarkCheck, LogOut, CircleCheck, SearchX, HardDrive, Clock, UserRound } from 'lucide';
import { fileIcon } from '../../Files/Scripts/file-icon.js';
import { dateTimeLabel } from '../../../Shared/Scripts/datetime.js';

const endpoint = routeUrl('activity');
const element = (tag, text = '') => {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
};
function button(text, action, style = '') {
    const control = element('button', text);
    control.type = 'button';
    control.className = style;
    const icon = {Compare:GitCompareArrows, Restore:ArchiveRestore, Purge:Trash2, Open:FolderOpen,
        Bookmark, Unbookmark:BookmarkCheck, 'Sign out':LogOut, 'Previous page':ChevronLeft, 'Next page':ChevronRight,
        'Reset column widths':Columns3, 'Clear recent files':Trash2, 'Close comparison':X, 'Restore as':ArchiveRestore,
        Cancel:X}[text];
    if (icon) {
        const label = element('span', text);
        label.className = 'visuallyHidden';
        control.replaceChildren(createElement(icon, {'aria-hidden':'true'}), label);
        control.classList.add('iconButton');
        control.title = text;
        control.setAttribute('aria-label', text);
    }
    if (action) control.onclick = async () => {
        if (control.disabled) return;
        try { await action(control); } catch (error) { fail(error); }
    };
    return control;
}
function size(bytes) {
    const scale = Math.min(3, Math.floor(Math.log(Math.max(1, bytes)) / Math.log(1024)));
    return Number((bytes / 1024 ** scale).toFixed(1)) + ' ' + ['B','KiB','MiB','GiB'][scale];
}

async function openPath(select, path) {
    const parts = path.split('/');
    const text = parts.pop() || 'Workspace';
    const data = await request(routeUrl('files', {operation:'get_content', id:path}));
    await select({id:path, text, type:data.type === 'folder' ? 'default' : 'file', parent:parts.join('/') || '/'});
}

export function startActivity(select, signal) {
    const panel = byId('activity');
    const notice = byId('shortcutNotice');
    const savedNotice = notice?.textContent;
    const results = byId('activityResults');
    const filters = byId('activityFilters');
    const pager = byId('activityPager');
    const section = panel.dataset.activityView;
    let page = 0, generation = 0;

    async function change(action, id = '', extra = {}) {
        if (shortcutKey && ['bookmark','unbookmark','clearRecent'].includes(action)) {
            changeShortcut(action, id);
            return load();
        }
        const data = await request(endpoint, {action, id, ...extra});
        if (action === 'restore') {
            notify('Restored ' + data.path);
        }
        if (action === 'retention') notify('Retention saved.');
        return load();
    }

    const logs = ['activity', 'errors', 'security'].includes(section);
    const sessions = section === 'sessions';
    const shortcuts = ['recent', 'bookmarks'].includes(section);
    const columns = logs ? [
        ['Path', 'path', 190, 100], ['Action', 'action', 110, 85], ['Status', 'status', 78], ['Date & time', 'at', 190, 150], ['IP address', 'ip', 128, 100],
    ] : sessions ? [
        ['Device', 'device', 190, 120], ['Signed in', 'started', 190, 150], ['Last seen', 'at', 190, 150], ['IP address', 'ip', 128, 100], ['Actions', null, 112],
    ] : [
        ['Path', 'path', 160, 100], ...(section === 'history' ? [['Type', 'action', 130, 120]] : []),
        ['Date & time', 'at', 190, 150], ['Actions', null, section === 'changes' ? 155 : (shortcuts ? 90 : 114)],
    ];
    let sort = 'at', direction = 'desc';
    const defaultWidths = columns.map(([, , width]) => width);
    const widths = [...defaultWidths];
    let fixedWidths = false;
    const widthKey = 'fileMagician.activityWidths.' + section;
    try {
        const saved = JSON.parse(localStorage.getItem(widthKey));
        if (Array.isArray(saved?.widths)) {
            for (const [index, [, , width, minimum = width]] of columns.entries()) {
                if (Number.isFinite(saved.widths[index])) widths[index] = Math.max(minimum, Math.min(saved.widths[index], 1600));
            }
            fixedWidths = saved.fixed === true;
        }
    } catch { /* Use the default column widths. */ }

    const resetWidths = button('Reset column widths');
    filters.append(resetWidths);

    function renderTable(rows, focusKey) {
        const scroll = element('div');
        scroll.className = 'activityTableScroll';
        scroll.tabIndex = 0;
        scroll.setAttribute('role', 'region');
        scroll.setAttribute('aria-label', 'Activity records');
        const table = element('table');
        const group = element('colgroup');
        const colElements = columns.map(() => element('col'));
        group.append(...colElements);
        table.append(group);
        const header = table.createTHead().insertRow();
        function applyWidths() {
            table.style.minWidth = widths.reduce((sum, width) => sum + width, 0) + 'px';
            for (const [index, col] of colElements.entries()) {
                col.style.width = index === 0 && !fixedWidths ? '' : widths[index] + 'px';
            }
            table.style.width = fixedWidths ? table.style.minWidth : '';
        }
        applyWidths();

        function fitWidth(index) {
            // Measure the header and visible records at their intrinsic widths.
            // Expanded comparison and restore rows span the table and are excluded.
            const measurement = element('table');
            measurement.className = 'activityColumnMeasure';
            measurement.inert = true;
            measurement.setAttribute('aria-hidden', 'true');
            measurement.createTHead().insertRow().append(header.cells[index].cloneNode(true));
            const body = measurement.createTBody();
            for (const row of table.querySelectorAll('tbody .activityRecord')) {
                body.insertRow().append(row.cells[index].cloneNode(true));
            }
            scroll.append(measurement);
            const width = Math.ceil(measurement.getBoundingClientRect().width);
            measurement.remove();
            return width;
        }

        let focused;
        for (const [index, [label, key, width, minimum = width]] of columns.entries()) {
            const heading = element('th');
            heading.scope = 'col';
            const grip = element('button');
            grip.type = 'button';
            grip.className = 'activityColumnGrip';
            grip.setAttribute('aria-label', 'Resize ' + label + ' column');
            grip.title = 'Drag to resize. Double-click or press Enter to fit the current page.';
            function resize(width) {
                if (!fixedWidths) {
                    widths[0] = Math.round(header.cells[0].getBoundingClientRect().width);
                    fixedWidths = true;
                }
                widths[index] = Math.max(minimum, Math.min(1600, Math.round(width)));
                applyWidths();
            }
            function saveWidths() {
                try { localStorage.setItem(widthKey, JSON.stringify({widths, fixed: fixedWidths})); }
                catch { /* Keep the widths for this visit. */ }
            }
            grip.onpointerdown = event => {
                if (event.button !== 0) return;
                const left = event.clientX;
                const width = heading.getBoundingClientRect().width;
                grip.setPointerCapture(event.pointerId);
                const move = next => resize(width + next.clientX - left);
                grip.addEventListener('pointermove', move);
                grip.addEventListener('lostpointercapture', () => {
                    grip.removeEventListener('pointermove', move);
                    saveWidths();
                }, {once:true});
            };
            const fit = () => {
                resize(fitWidth(index));
                saveWidths();
            };
            grip.ondblclick = fit;
            grip.onkeydown = event => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    fit();
                    return;
                }
                if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
                event.preventDefault();
                resize(heading.getBoundingClientRect().width + (event.key === 'ArrowRight' ? 16 : -16));
                saveWidths();
            };
            if (key) {
                const sortButton = button(label, () => {
                    direction = sort === key && direction === 'asc' ? 'desc' : 'asc';
                    sort = key;
                    return load(0, key);
                }, 'activitySort');
                if (sort === key) {
                    heading.setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending');
                    sortButton.append(createElement(direction === 'asc' ? ChevronUp : ChevronDown, {'aria-hidden':'true'}));
                }
                if (key === focusKey) focused = sortButton;
                heading.append(sortButton, grip);
            } else {
                heading.append(label, grip);
            }
            header.append(heading);
        }
        table.createTBody().append(...rows.map(item));
        scroll.append(table);
        resetWidths.disabled = false;
        resetWidths.onclick = () => {
            widths.splice(0, widths.length, ...defaultWidths);
            fixedWidths = false;
            try { localStorage.removeItem(widthKey); } catch { /* Reset the current table even without storage. */ }
            applyWidths();
            scroll.scrollLeft = 0;
        };
        results.append(scroll);
        focused?.focus({preventScroll:true});
    }

    function item(row) {
        const line = element('tr');
        line.className = 'activityRecord';
        const cell = content => {
            const field = line.insertCell();
            field.append(content ?? '—');
            return field;
        };
        const heading = element('div');
        heading.className = 'activityRecordTitle';
        if (row.path) heading.append(fileIcon(row.path));
        heading.append(element('strong', row.path || row.device || '—'));
        const detail = cell(heading);
        if (row.target && row.target !== row.path) detail.append(element('small', '→ ' + row.target));
        if (row.detail) detail.append(element('small', row.detail));
        if (section === 'changes' && row.staged) detail.append(element('small', 'Staged for publication'));
        if (logs) {
            cell(row.action.replaceAll('_', ' '));
            const status = element('span', row.status);
            status.className = row.status >= 400 ? 'activityBadge failed' : 'activityBadge';
            cell(status);
        }
        if (sessions) cell(dateTimeLabel(element('small'), row.started));
        if (section === 'history') {
            const badge = element('span', row.action === 'delete' ? 'Deleted' : 'Previous version');
            badge.className = 'activityBadge';
            cell(badge);
        }
        const timestamp = cell(dateTimeLabel(element('small'), row.at));
        timestamp.className = 'activityTimestamp';
        if (logs || sessions) cell(row.ip || '—');
        if (logs) return line;

        const controls = element('div');
        controls.className = 'activityActions';
        cell(controls);
        let expanded;
        function showDetails(content) {
            expanded?.remove();
            expanded = element('tr');
            expanded.className = 'activityDetails';
            const field = expanded.insertCell();
            field.colSpan = columns.length;
            field.append(content);
            line.after(expanded);
        }

        if (sessions) {
            controls.append(row.current ? element('span', 'This session') :
                button('Sign out', async trigger => {
                    if (await decide('Sign out this session?', 'Sign out', trigger)) await change('revoke', row.id);
                }));
        } else if (section === 'changes') {
            const open = element('a', 'Open in Image Editor');
            open.href = routeUrl('image', {image:row.path});
            open.target = '_blank';
            open.rel = 'noopener';
            controls.append(open);
        } else if (shortcuts) {
            controls.append(button('Open', () => openPath(select, row.path)), button(row.starred ? 'Unbookmark' : 'Bookmark',
                () => change(row.starred ? 'unbookmark' : 'bookmark', row.path)));
        } else {
            controls.append(button('Compare', async () => {
                const data = await request(routeUrl('activity', {section:'compare', id:row.id}));
                if (!line.isConnected) return;
                const comparison = element('section');
                comparison.className = 'comparison';
                for (const [label, text] of [['Saved copy', data.previous], ['Current file', data.current]]) {
                    const column = element('div');
                    column.append(element('strong', label), element('pre', text ?? 'No current file'));
                    comparison.append(column);
                }
                comparison.append(button('Close comparison', () => { expanded.remove(); controls.firstElementChild.focus(); }));
                showDetails(comparison);
            }), button('Restore', () => {
                const form = element('form');
                const name = element('input');
                name.required = true;
                name.value = row.path.split('/').pop();
                name.setAttribute('aria-label', 'Restore as');
                const submit = button('Restore as');
                submit.type = 'submit';
                form.append(name, submit, button('Cancel', () => {
                    expanded.remove();
                    controls.querySelector('[aria-label="Restore"]').focus();
                }));
                form.onsubmit = event => {
                    event.preventDefault();
                    change('restore', row.id, {name:name.value}).catch(fail);
                };
                showDetails(form);
                name.select();
            }), button('Purge', async trigger => {
                if (await decide('Permanently remove this stored copy of ' + row.path + '?', 'Purge', trigger)) {
                    await change('purge', row.id);
                }
            }, 'danger'));
        }
        return line;
    }

    function storage(data) {
        const layout = element('div');
        layout.className = 'storageOverview';
        function card(title, icon, className = '') {
            const section = element('section');
            section.className = 'storageCard ' + className;
            const heading = element('h2');
            heading.append(createElement(icon, {'aria-hidden':'true'}), title);
            section.append(heading);
            layout.append(section);
            return section;
        }
        const usage = card('Storage usage', HardDrive, 'storageUsage');
        const used = data.files + data.history;
        const summary = element('p');
        summary.className = 'storageTotal';
        summary.append(element('strong', size(used)), element('span', 'of ' + size(data.quota) + ' used'));
        const bar = element('progress');
        bar.max = data.quota;
        bar.value = used;
        bar.setAttribute('aria-label', size(used) + ' of ' + size(data.quota) + ' used');
        const metrics = element('dl');
        metrics.className = 'storageMetrics';
        for (const [label, value] of Object.entries({
            'Workspace':size(data.files), 'Recovery files':size(data.history), 'Versions':data.versions,
            'Trash':data.trash, 'Activity records':data.events, ['SQLite · schema ' + data.schema]:size(data.database)
        })) {
            const cell = element('div');
            cell.append(element('dt', label), element('dd', value));
            metrics.append(cell);
        }
        usage.append(summary, bar, metrics);

        const retention = card('Log retention', Clock);
        const form = element('form');
        form.className = 'retentionSettings';
        const days = element('input');
        Object.assign(days,{type:'number', min:1, max:365, value:data.days, required:true});
        const field = element('label','Keep logs for (days)');
        field.append(days);
        const save = element('button','Save retention');
        save.className = 'primary';
        form.append(field, save);
        form.onsubmit = async event => {
            event.preventDefault();
            if (+days.value < data.days && !await decide('Delete older activity records now?', 'Apply', days)) return;
            change('retention', '', {days:days.value}).catch(fail);
        };
        retention.append(form, element('small','Up to 50,000 events across the installation. Retention never deletes files or versions.'));
        const identity = card('Account', UserRound);
        const email = element('p', data.email);
        email.className = 'storageEmail';
        identity.append(email);
        results.append(layout);
        if (!data.managed) {
            identity.append(element('small','The server environment manages these credentials.'));
            return;
        }
        const account = element('form');
        account.className = 'accountSettings';
        account.method = 'post';
        for (const [name,label] of Object.entries({email:'Email',current:'Current password',password:'New password',confirm:'Confirm password'})) {
            const field = element('label',label);
            const input = element('input');
            input.name = name;
            input.required = true;
            input.type = name === 'email' ? 'email' : 'password';
            input.autocomplete = name === 'email' ? 'username' : name === 'current' ? 'current-password' : 'new-password';
            if (name === 'email') input.value = data.email;
            field.append(input);
            account.append(field);
        }
        const update = element('button','Update account');
        update.className = 'primary';
        account.append(element('small','Use 15–72 bytes. Updating credentials signs out all sessions.'), update);
        account.onsubmit = async event => {
            event.preventDefault();
            if (!await decide('Update your account and sign out everywhere? Save open edits first.', 'Update', event.submitter)) return;
            try {
                await request(endpoint, {action:'account', ...Object.fromEntries(new FormData(account))});
                location.assign(document.body.dataset.loginUrl);
            } catch (error) { fail(error); }
        };
        identity.append(account);
    }

    async function load(next = page, focusKey = null) {
        if (signal?.aborted) return;
        const version = ++generation;
        resetWidths.disabled = true;
        resetWidths.onclick = null;
        page = next;
        const local = shortcutKey && ['recent','bookmarks'].includes(section);
        if (notice) notice.hidden = !local;
        filters.hidden = section === 'storage';
        const query = new URLSearchParams({section, page, sort, direction, q:filters.elements.q.value});
        for (const key of ['from','until']) {
            const value = filters.elements[key].value;
            if (!value) continue;
            const day = new Date(value + 'T00:00:00');
            if (key === 'until') day.setDate(day.getDate()+1);
            query.set(key, day.getTime()/1000);
        }
        pager.replaceChildren();
        const finish = showSkeleton(results, 'Loading activity');
        try {
            const data = local ? browseShortcuts(section, query, page) : await request(routeUrl('activity', query), undefined, {signal});
            if (signal?.aborted || version !== generation) return;
            results.replaceChildren();
            if (local) notice.textContent = data.temporary
                ? 'Browser storage is blocked or full. Changes to these lists will be lost when you reload or close this tab.'
                : savedNotice;
            if (section === 'storage') return storage(data);
            if (!data.rows.length && page) return load(page - 1);
            if (section === 'history') results.append(element('small','Saved versions and deleted items appear here until you restore or purge them.'));
            if (!data.rows.length) {
                const filtered = ['q','from','until'].some(key => query.get(key));
                const empty = element('div');
                empty.className = 'activityEmpty';
                const messages = {activity:'No activity recorded yet', errors:'No errors recorded', security:'No sign-ins recorded yet',
                    sessions:'No sessions found', history:'No history yet', versions:'No saved versions', trash:'Trash is empty',
                    bookmarks:'No bookmarks yet', recent:'No recent files yet', changes:'No image edits yet'};
                const icon = section === 'bookmarks' ? Bookmark : CircleCheck;
                empty.append(createElement(filtered ? SearchX : icon, {'aria-hidden':'true'}),
                    element('p', filtered ? 'No matching records' : (messages[section] || 'No records yet')));
                if (filtered) empty.append(element('small', 'Try a different search or clear the filters.'));
                else if (section === 'bookmarks') empty.append(element('small', 'Bookmark a file or folder from its Explorer menu.'));
                results.append(empty);
            }
            if (data.rows.length) renderTable(data.rows, focusKey);
            if (page || data.more) {
                const previous = button('Previous page', () => load(page - 1));
                const next = button('Next page', () => load(page + 1));
                previous.disabled = page === 0;
                next.disabled = !data.more;
                pager.append(previous, element('span', 'Page ' + (page + 1)), next);
            }
            if (section === 'recent' && data.rows.length) pager.append(button('Clear recent files', async trigger => {
                if (await decide('Clear the recent files list?', 'Clear', trigger)) await change('clearRecent');
            }, 'danger'));
            panel.scrollTop = 0;
        } catch (error) {
            if (!signal?.aborted && version === generation) results.replaceChildren(element('p',error.message));
        } finally {
            finish();
        }
    }
    if (shortcutKey) window.addEventListener('storage', event => {
        if (notice && !notice.hidden && (event.key === shortcutKey || event.key === null)) load();
    }, {signal});
    filters.onsubmit = event => { event.preventDefault(); load(0); };
    filters.onreset = () => {
        // The form's native reset happens after the reset event is dispatched.
        setTimeout(() => load(0), 0);
    };
    load();
    return load;
}
