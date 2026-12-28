import { createElement, RotateCcw, Trash2 } from 'lucide';
import { ensureReviewPath, routeUrl, withSettingsState } from '../../../Shared/Scripts/routes.js';
import { reviewFromUrl, reviewUrl, sameReview } from './review-url.js';
import { preference } from '../../../Shared/Scripts/preferences.js';
import { byId, fileEvents, mutate, notify, request } from '../../../Shared/Scripts/api.js';
import { switchSidebar } from '../../Files/Scripts/sidebar.js';
import { decide } from '../../../Shared/Scripts/panels.js';
import { warmDiff } from './diff.js';
import { comparisonView } from './comparison.js';
import { openSourceDiff } from '../../Editor/Scripts/editor.js';
import { fileIcon } from '../../Files/Scripts/file-icon.js';
import { showSkeleton } from '../../../Shared/Scripts/loading.js';
import { dateTimeLabel } from '../../../Shared/Scripts/datetime.js';

const endpoint = routeUrl('source');
function element(tag, text) {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
}

export function startSourceControl(refreshWorkspace, openFile) {
    const panel = byId('sourcePanel'), status = byId('sourceStatus'), changes = byId('sourceChanges');
    const form = byId('checkpointForm'), message = byId('checkpointMessage'), save = byId('checkpointSave');
    const all = byId('sourceAll'), diff = byId('sourceDiff');
    let head, version = 0, review = 0, rows = [], saving = false, activePath = '', restoringReview = false;
    let restoreEpoch = 0, restorePending = false;
    function markActive() {
        for (const button of panel.querySelectorAll('[data-source-path]')) {
            const active = button.dataset.sourcePath === activePath;
            if (active) button.setAttribute('aria-current', 'true');
            else button.removeAttribute('aria-current');
        }
    }
    fileEvents.addEventListener('activecomparison', event => {
        if (restorePending && !restoringReview) { restoreEpoch++; restorePending = false; }
        activePath = event.detail.id || ''; markActive();
        const selected = event.detail.review;
        if (!selected) {
            if (reviewFromUrl() && !document.querySelector('#filesTab .tab.active')) {
                window.history.replaceState({...window.history.state, review:null}, '', withSettingsState(routeUrl('manager')));
            }
            return;
        }
        if (!sameReview(reviewFromUrl(), selected)) {
            window.history[restoringReview ? 'replaceState' : 'pushState']({...window.history.state, review:selected}, '', withSettingsState(reviewUrl(selected)));
        }
    });
    fileEvents.addEventListener('workspaceviewchange', () => {
        if (restorePending) { restoreEpoch++; restorePending = false; }
        activePath = '';
        markActive();
    });
    const records = byId('sourceRecords'), history = byId('sourceHistory'), working = byId('sourceWorking');
    const comparison = byId('checkpointCompare'), from = byId('compareFrom'), to = byId('compareTo');
    const older = byId('compareOlder');
    let inHistory = false, opened = '', nextPage = '', pairVersion = 0;
    function setBusy(busy) {
        saving = busy;
        working.disabled = history.disabled = busy;
        records.inert = form.inert = busy;
        updateSelection();
    }
    const selected = () => rows.filter(row => row.input.checked);

    function updateSelection() {
        const count = selected().length;
        all.checked = count > 0 && count === rows.length;
        all.indeterminate = count > 0 && count < rows.length;
        save.disabled = saving || !count || !message.value.trim();
    }
    all.onchange = () => {
        for (const {input} of rows) input.checked = all.checked;
        updateSelection();
    };
    message.oninput = updateSelection;

    const pendingDiffs = new Map();
    async function inspect(file, query = {head, hash:file.hash}, restoredLine, restoreTicket) {
        if (restoreTicket === undefined && restorePending) { restoreEpoch++; restorePending = false; }
        warmDiff();
        await ensureReviewPath();
        if (restoreTicket !== undefined && restoreTicket !== restoreEpoch) return;
        const {checkpoint} = query;
        const key = 'diff:' + JSON.stringify([file.path, query.head ?? null, checkpoint ?? null, query.from ?? null, query.to ?? null]);
        const token = Symbol();
        const original = query.from ? (from.selectedOptions[0]?.text || query.from) : checkpoint ? 'Parent checkpoint' : 'Latest checkpoint';
        const compared = query.to ? (to.selectedOptions[0]?.text || query.to) : checkpoint ? 'Selected checkpoint' : 'Workspace';
        const reviewState = {path:file.path, checkpoint:checkpoint || '', from:query.from || '', to:query.to || '', line:restoredLine ?? 0};
        let pane;
        restoringReview = restoreTicket !== undefined;
        try {
            pane = openSourceDiff(key, file.path, container => {
                container.replaceChildren(element('p', 'Loading comparison…'));
            }, reviewState);
        } finally { restoringReview = false; }
        if (matchMedia('(max-width: 720px)').matches && !byId('explorer').hidden) byId('toggleExplorer').click();
        if (pane.dataset.dirty === 'true') return;
        pendingDiffs.set(key, token);
        const current = () => pane.isConnected && pendingDiffs.get(key) === token;
        try {
            const data = await request(routeUrl('source', {...query, path:file.path}));
            if (!current()) return;
            let toolbar;
            if (data.summary) {
                const heading = element('h3', file.path);
                pane.replaceChildren(heading, element('p', data.summary));
                toolbar = pane;
            } else {
                toolbar = comparisonView(pane, {path:file.path, original, compared, data,
                    workspace:!checkpoint && !query.from && data.after !== null, initialLine:restoredLine,
                    onPosition:line => {
                        reviewState.line = line;
                        if (sameReview(reviewFromUrl(), reviewState) && !pane.hidden) {
                            window.history.replaceState({...window.history.state, review:reviewState}, '', withSettingsState(reviewUrl(reviewState)));
                        }
                    }});
            }
            if (checkpoint) {
                if (data.restoreNotice) toolbar.append(element('span', data.restoreNotice));
                else {
                    const previous = data.source !== checkpoint;
                    const button = element('button', previous ? 'Restore version before deletion' : 'Restore this file');
                    button.onclick = async () => {
                        const verb = data.expected ? 'Replace the workspace copy of ' : 'Recreate ';
                        if (!await decide(verb + file.path + ' with this saved version?', 'Restore file', button) ||
                            !current() || saving) return;
                        button.disabled = true;
                        setBusy(true);
                        try {
                            await request(endpoint, {action:'restore', checkpoint:data.source, path:file.path, expected:data.expected});
                            refreshWorkspace(file.path);
                            notify('Restored ' + file.path);
                            if (current()) await inspect(file, query);
                        } catch (error) {
                            if (current()) pane.append(element('p', error.message));
                        } finally {
                            button.disabled = false;
                            setBusy(false);
                        }
                    };
                    toolbar.append(button);
                }
            }
        } catch (error) {
            if (current()) pane.textContent = error.message;
        }
    }

    function fileButton(file, query) {
        const button = element('button', file.path);
        button.dataset.sourcePath = file.path;
        button.onclick = () => inspect(file, query);
        const row = element('div', '');
        row.className = 'checkpointFile';
        row.append(button, element('small', file.kind));
        return row;
    }

    async function comparePair() {
        const page = version, ticket = ++pairVersion;
        review++;
        diff.replaceChildren();
        records.replaceChildren();
        const pair = {from:from.value, to:to.value};
        if (!pair.from || !pair.to) return;
        status.textContent = 'Comparing checkpoints…';
        try {
            const result = await request(routeUrl('source', pair));
            if (page !== version || ticket !== pairVersion) return;
            const count = result.changes.length;
            status.textContent = count ? count + (count === 1 ? ' changed file' : ' changed files') : 'No file differences.';
            for (const file of result.changes) records.append(fileButton(file, pair));
            markActive();
        } catch (error) {
            if (page === version && ticket === pairVersion) status.textContent = error.message;
        }
    }

    async function loadChoices(cursor, previous = []) {
        const ticket = version;
        older.disabled = true;
        try {
            const result = await request(routeUrl('source', {history:'1', cursor}));
            if (ticket !== version) return;
            for (const select of [from,to]) {
                const known = new Set(Array.from(select.options, option => option.value));
                for (const entry of result.rows) {
                    if (known.has(entry.id)) continue;
                    const option = new Option('', entry.id);
                    dateTimeLabel(option, entry.at, entry.message + ' · ', ' · ' + entry.id.slice(0,8));
                    select.add(option);
                }
            }
            nextPage = result.next;
            older.hidden = !nextPage;
            if (cursor) return;
            // Refresh keeps the chosen endpoints even when they came from an older page.
            for (const option of previous) {
                for (const select of [from,to]) {
                    if (!Array.from(select.options).some(item => item.value === option.value)) {
                        select.add(option.cloneNode(true));
                    }
                }
            }
            if (from.options.length < 2) {
                status.textContent = 'Save at least two checkpoints to compare them.';
                return;
            }
            from.disabled = to.disabled = false;
            from.value = previous[0]?.value ?? from.options[1].value;
            to.value = previous[1]?.value ?? to.options[0].value;
            await comparePair();
        } catch (error) {
            if (ticket === version) status.textContent = error.message;
        } finally {
            if (ticket === version) older.disabled = false;
        }
    }

    function showComparison() {
        const previous = comparison.hidden || from.disabled ? [] : [from.selectedOptions[0], to.selectedOptions[0]];
        version++;
        review++;
        comparison.hidden = false;
        from.disabled = to.disabled = true;
        from.replaceChildren();
        to.replaceChildren();
        records.replaceChildren();
        diff.replaceChildren();
        older.hidden = true;
        status.textContent = 'Loading checkpoints…';
        return loadChoices('', previous);
    }
    from.onchange = to.onchange = comparePair;
    older.onclick = () => loadChoices(nextPage);
    byId('compareBack').onclick = () => showHistory();

    async function openCheckpoint(id) {
        const ticket = ++version;
        review++;
        opened = id;
        diff.replaceChildren();
        records.replaceChildren();
        status.textContent = 'Opening checkpoint…';
        try {
            const result = await request(routeUrl('source', {checkpoint:id}));
            if (ticket !== version) return;
            status.replaceChildren(dateTimeLabel(element('span', ''), result.at, result.message + ' · ', ' · ' + id.slice(0,8)));
            const back = element('button', 'Back to history');
            back.onclick = () => showHistory();
            records.append(back, element('h3', 'Changes in this checkpoint'));
            const changed = new Set(result.changes.map(file => file.path));
            for (const file of result.changes) records.append(fileButton(file, {checkpoint:id}));
            markActive();
            const others = result.files.filter(path => !changed.has(path)).sort();
            if (others.length) {
                const details = element('details', '');
                details.append(element('summary', 'Unchanged files (' + others.length + ')'));
                for (const path of others) details.append(fileButton({path, kind:'Unchanged'}, {checkpoint:id}));
                records.append(details);
            }
        } catch (error) {
            if (ticket === version) status.textContent = error.message;
        }
    }

    async function showHistory(cursor = '') {
        const ticket = ++version;
        review++;
        opened = '';
        diff.replaceChildren();
        form.hidden = true;
        records.hidden = false;
        if (!cursor) {
            comparison.hidden = true;
            records.replaceChildren();
        }
        status.textContent = 'Loading checkpoint history…';
        try {
            const result = await request(routeUrl('source', {history:'1',cursor}));
            if (ticket !== version) return;
            records.querySelector('[data-older]')?.remove();
            status.textContent = result.rows.length ? 'Checkpoints, newest first' : 'No checkpoints yet.';
            if (!cursor) {
                const compare = element('button', 'Compare checkpoints');
                compare.onclick = showComparison;
                records.append(compare);
            }
            for (const checkpoint of result.rows) {
                const button = element('button', checkpoint.message);
                button.onclick = () => openCheckpoint(checkpoint.id);
                const row = element('div', '');
                row.className = 'checkpointRow';
                row.append(button, dateTimeLabel(element('small', ''), checkpoint.at, '', ' · ' + checkpoint.id.slice(0,8)));
                records.append(row);
            }
            if (result.next) {
                const more = element('button', 'Load older checkpoints');
                more.dataset.older = '';
                more.onclick = () => showHistory(result.next);
                records.append(more);
            }
        } catch (error) {
            if (ticket === version) status.textContent = error.message;
        }
    }

    function switchView(historical) {
        comparison.hidden = true;
        inHistory = historical;
        history.setAttribute('aria-pressed', String(historical));
        working.setAttribute('aria-pressed', String(!historical));
        if (historical) return showHistory();
        records.hidden = true;
        return load();
    }

    async function load() {
        const ticket = ++version;
        review++;
        form.hidden = true;
        const finish = showSkeleton(changes, 'Loading workspace changes');
        diff.replaceChildren();
        rows = [];
        status.textContent = 'Checking workspace files…';
        try {
            const result = await request(endpoint);
            if (ticket !== version) return;
            head = result.head;
            const baseline = head ? 'Latest checkpoint: ' + result.message : 'Select files for your first checkpoint.';
            status.textContent = result.backend + ' · ' + baseline + ' ' +
                (result.changes.length ? result.changes.length + ' changed.' : 'No changes.');
            for (const file of result.changes) {
                const row = document.createElement('div');
                const input = document.createElement('input');
                input.type = 'checkbox';
                input.setAttribute('aria-label', 'Include ' + file.path);
                input.onchange = updateSelection;
                const button = element('button', '');
                button.type = 'button';
                button.className = 'sourceFile';
                const icon = fileIcon(file.path);
                const name = element('span', file.path);
                name.className = 'sourcePath';
                button.append(icon, name);
                button.title = file.path;
                button.dataset.sourcePath = file.path;
                let clickVersion = 0;
                button.onclick = async () => {
                    const ticket = ++clickVersion;
                    await ensureReviewPath();
                    if (ticket === clickVersion) inspect(file);
                };
                if (file.kind !== 'Deleted') button.ondblclick = () => { clickVersion++; openFile(file.path); };
                const statusBadge = element('small', ({Added:'A', Modified:'M', Deleted:'D', Untracked:'U'})[file.kind] || '?');
                statusBadge.className = 'changeStatus status' + file.kind;
                statusBadge.title = file.kind;
                statusBadge.setAttribute('aria-label', file.kind);
                const action = (label, icon, handler) => {
                    const actionButton = document.createElement('button');
                    actionButton.type = 'button'; actionButton.className = 'sourceRowAction';
                    actionButton.title = label + ' ' + file.path;
                    actionButton.setAttribute('aria-label', actionButton.title);
                    actionButton.append(createElement(icon, {'aria-hidden':'true'}));
                    actionButton.onclick = () => handler(actionButton);
                    return actionButton;
                };
                const revert = action('Revert', RotateCcw, async trigger => {
                    const added = file.kind === 'Added' || file.kind === 'Untracked';
                    const prompt = added ? 'Move added file ' + file.path + ' to private trash?' :
                        'Revert ' + file.path + ' to the latest checkpoint?';
                    if (!await decide(prompt, added ? 'Move to trash' : 'Revert', trigger) || saving) return;
                    setBusy(true);
                    try {
                        const result = await request(endpoint, {action:'revert', path:file.path, head, hash:file.hash});
                        if (result.removed) fileEvents.dispatchEvent(new CustomEvent('pathchange', {detail:{from:file.path, to:null}}));
                        refreshWorkspace(file.path);
                        notify(added ? 'Moved to trash.' : 'File reverted to latest checkpoint.');
                        await load();
                    } catch (error) { notify(error.message, true); }
                    finally { setBusy(false); }
                });
                row.append(input, button, statusBadge, revert);
                if (file.kind !== 'Deleted') row.append(action('Delete', Trash2, async trigger => {
                    if (!await decide('Move ' + file.path + ' to private trash?', 'Move to trash', trigger) || saving) return;
                    setBusy(true);
                    try {
                        await mutate('delete_node', {id:file.path});
                        refreshWorkspace(file.path);
                        notify('Moved to trash.');
                        await load();
                    } catch (error) { notify(error.message, true); }
                    finally { setBusy(false); }
                }));
                changes.append(row);
                rows.push({input, file});
            }
            markActive();
            form.hidden = !rows.length;
            updateSelection();
        } catch (error) {
            if (ticket === version) status.textContent = error.message;
        } finally {
            finish();
        }
    }
    form.onsubmit = async event => {
        event.preventDefault();
        if (saving || save.disabled) return;
        setBusy(true);
        try {
            await request(endpoint, {head, message:message.value, files:JSON.stringify(selected().map(row => row.file))});
            message.value = '';
            notify('Checkpoint saved.');
            await load();
        } catch (error) {
            status.textContent = error.message;
        } finally {
            setBusy(false);
        }
    };
    history.onclick = () => switchView(true);
    working.onclick = () => switchView(false);
    function refresh() {
        if (saving) return;
        if (!comparison.hidden) return showComparison();
        return inHistory ? (opened ? openCheckpoint(opened) : showHistory()) : load();
    }
    refresh.open = () => {
        if (!saving) switchView(preference('source.history','false') === 'true');
    };
    refresh.restoreReview = async function(state) {
        if (!state) return;
        const ticket = ++restoreEpoch;
        restorePending = true;
        try {
            switchSidebar('sidebarSource');
            if (state.checkpoint) {
                await switchView(true);
                if (ticket !== restoreEpoch) return;
                await openCheckpoint(state.checkpoint);
                if (ticket !== restoreEpoch) return;
                await inspect({path:state.path}, {checkpoint:state.checkpoint}, state.line, ticket);
            } else if (state.from && state.to) {
                await switchView(true);
                if (ticket !== restoreEpoch) return;
                await showComparison();
                if (ticket !== restoreEpoch) return;
                for (const [select, value] of [[from,state.from], [to,state.to]]) {
                    if (!Array.from(select.options).some(option => option.value === value)) select.add(new Option(value.slice(0,8), value));
                    select.value = value;
                }
                await comparePair();
                if (ticket !== restoreEpoch) return;
                await inspect({path:state.path}, {from:state.from,to:state.to}, state.line, ticket);
            } else {
                await switchView(false);
                if (ticket !== restoreEpoch) return;
                const file = rows.find(row => row.file.path === state.path)?.file;
                if (!file) throw new Error('This file no longer has changes in the workspace.');
                await inspect(file, {head, hash:file.hash}, state.line, ticket);
            }
        } catch (error) { if (ticket === restoreEpoch) notify(error.message, true); }
        finally { if (ticket === restoreEpoch) restorePending = false; }
    };
    return refresh;
}
