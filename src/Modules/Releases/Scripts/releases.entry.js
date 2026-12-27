import { byId, request } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { startProfile } from '../../Auth/Scripts/profile.js';
import { startSettingsDrawer } from '../../../Shared/Scripts/systemView.js';
import { startProjectNotes } from '../../Notes/Scripts/project-notes.js';
import { renderDiff } from '../../SourceControl/Scripts/diff.js';

const status = byId('releaseStatus');
const workspace = byId('stageWorkspace');
const plan = byId('stagePlan');
const api = (action, fields = {}) => request(routeUrl('releaseApi'), {action, ...fields});
const bytes = n => n < 1024 ? n + ' B' : n < 1048576 ? Math.ceil(n / 1024) + ' KiB' : (n / 1048576).toLocaleString(undefined, {maximumFractionDigits:3}) + ' MiB';
const date = seconds => new Date(seconds * 1000).toLocaleString();
let selected = new URLSearchParams(location.search).get('workspace');
let snapshot, busy = false;

function node(tag, text = '', className = '') {
    return Object.assign(document.createElement(tag), {textContent:text, className});
}

async function run(work) {
    if (busy) return;
    busy = true;
    status.removeAttribute('data-error');
    status.textContent = 'Working…';
    workspace.setAttribute('aria-busy','true');
    byId('createStage').inert = true;
    try {
        const message = await work();
        status.textContent = typeof message === 'string' ? message : '';
    } catch (error) {
        status.setAttribute('data-error','');
        status.textContent = error.message + ' Refresh to check the latest state.';
        status.scrollIntoView({block:'nearest'});
    } finally {
        busy = false;
        workspace.removeAttribute('aria-busy');
        byId('createStage').inert = false;
    }
}

function button(label, work, primary = false) {
    const control = node('button', label, primary ? 'primary' : '');
    control.type = 'button';
    control.onclick = () => run(work);
    return control;
}

function link(label, href) {
    return Object.assign(node('a', label), {href, target:'_blank', rel:'noopener noreferrer'});
}

function pages(parent, items, render, tag = 'div') {
    const pageSize = 50;
    const list = node(tag);
    const controls = node('div', '', 'releaseActions');
    let start = 0;
    const previous = button('Previous page', () => display(start - pageSize));
    const range = node('span');
    range.setAttribute('aria-live','polite');
    const next = button('Next page', () => display(start + pageSize));
    function display(offset) {
        start = offset;
        list.replaceChildren(...items.slice(start, start + pageSize).map(render));
        list.scrollTop = 0;
        range.textContent = (start + 1) + '–' + Math.min(start + pageSize, items.length) + ' of ' + items.length;
        previous.disabled = !start;
        next.disabled = start + pageSize >= items.length;
    }
    parent.append(list);
    if (items.length > pageSize) {
        controls.append(previous, range, next);
        parent.append(controls);
    }
    display(0);
}

function showRows(parent, rows, stage) {
    pages(parent, rows, ({path,kind}) => {
        const row = node('div','','releaseRow');
        row.append(node('strong', kind, kind === 'Conflict' ? 'releaseWarning' : ''), node('span',path));
        if (stage) {
            const diff = node('div','','releaseDiff');
            const actions = node('div','','releaseActions');
            for (const side of ['base','live']) {
                actions.append(button('Compare with ' + side, async () => {
                    const text = await api('diff',{id:stage.id,path});
                    diff.replaceChildren(node('strong', side + ' → staging'));
                    renderDiff(diff, text[side], text.stage);
                }));
            }
            actions.append(button('Close diff', () => diff.replaceChildren()));
            row.append(actions, diff);
        }
        return row;
    });
}

function previewPanel(stage) {
    const panel = node('details');
    const preview = stage.preview;
    const path = node('code',stage.path);
    panel.append(node('summary','Preview setup'), node('p','Point a separate, password-protected host at this folder only. Configure DNS and TLS with your host.'), path,
        node('p','Test access in a signed-out browser. This check confirms the marker only. It cannot verify authentication, databases, external services or jobs.'));
    const url = Object.assign(node('input'),{type:'url', placeholder:'https://staging.example.com/', value:preview?.url || ''});
    url.setAttribute('aria-label','Preview URL');
    const key = {id:stage.id, confirm:stage.id};
    const actions = node('div','','releaseActions');
    actions.append(url, button('Check URL', async () => {
        if (!url.value || !url.reportValidity()) return 'Enter a preview URL.';
        if (!confirm('Have you restricted access and configured separate test services?')) return;
        await api('preview',{...key,url:url.value});
        await refresh();
        workspace.querySelector('details').open = true;
        return 'Open the marker and enter the code displayed by your preview site.';
    }));
    panel.append(actions);
    if (preview?.marker && preview.expires * 1000 <= Date.now()) {
        panel.append(node('p','The marker expired. Check the URL again.'));
    } else if (preview?.marker) {
        const input = Object.assign(node('input'),{placeholder:'Code from marker'});
        input.setAttribute('aria-label','Preview code');
        const check = node('div','','releaseActions');
        check.append(link('Open marker',preview.marker), input, button('Verify marker', async () => {
            if (!input.value.trim()) return 'Enter the code shown by the preview site.';
            await api('preview',{...key,code:input.value.trim()});
            await refresh();
            return 'Preview marker confirmed.';
        }));
        panel.append(check);
    }
    return panel;
}

async function compare(stage, panel) {
    panel.replaceChildren();
    const id = stage.id;
    const review = await api('compare',{id});
    const deletions = review.rows.filter(row => row.kind === 'Delete').length;
    panel.append(node('h3',review.count + ' file changes to publish · ' + deletions + ' deletions · ' + review.conflicts + ' conflicts'),
        node('p','Live-only changes and identical versions stay untouched. Changes are compared with the original snapshot.'));
    panel.append(node('p',review.isolation.message,review.isolation.risk ? 'releaseWarning' : 'releaseMeta'));
    if (review.skipped.length) {
        const exclusions = node('details');
        exclusions.append(node('summary','Excluded paths (' + review.skipped.length + ')'));
        pages(exclusions, review.skipped, path => node('li',path), 'ul');
        panel.append(exclusions);
    }
    showRows(panel,review.rows,stage);
    if (!review.count) return;
    const keep = Object.assign(node('input'), {type:'checkbox'});
    const method = node('select');
    method.setAttribute('aria-label','Publishing method');
    method.append(new Option('Publish changed files','files'));
    if (review.directory) {
        method.append(new Option('Switch static directory','directory'));
        panel.append(method,node('p','Directory switching retains the previous static site. Check document-root mapping, caches and existing requests on your host. External storage and databases stay separate.'));
    } else panel.append(node('small', review.reason || 'Directory switching requires a host-configured static release link.'));
    const publish = button('Publish changed files', async () => {
        const scope = review.rows.length > 50 ? ' across all pages' : '';
        if (!confirm(method.selectedOptions[0].text + '. Publish ' + review.count + ' changes' + scope + ' to live, including ' + deletions + ' deletions?')) return;
        const result = await api('publish',{id,confirm:id,revision:review.revision,keepLive:keep.checked ? '1' : '0',method:method.value});
        if (result.switched) {
            if (result.warning) alert(result.warning);
            return location.reload();
        }
        await refresh();
        return result.warning || 'Published. Review the release history for rollback.';
    },true);
    method.onchange = () => { publish.textContent = method.selectedOptions[0].text; };
    if (review.conflicts) {
        const label = node('label','Keep live versions of all conflicts');
        label.prepend(keep);
        publish.disabled = true;
        keep.onchange = () => { publish.disabled = !keep.checked; };
        panel.append(label);
    }
    panel.append(node('p','Each affected file is backed up before publishing. Visitors may see a mix of versions. Rollback restores files only. It cannot undo database changes, messages, payments or API calls.'), publish);
}

function displayStage(stage) {
    workspace.replaceChildren();
    if (!stage) {
        selected = null;
        const url = new URL(location.href);
        url.searchParams.delete('workspace');
        history.replaceState(null,'',url);
        workspace.append(node('h2','Prepare a change'),node('p','Create an isolated copy, edit it in the workspace and compare it with live before publishing.'));
        return;
    }
    selected = stage.id;
    const url = new URL(location.href);
    url.searchParams.set('workspace',selected);
    history.replaceState(null,'',url);
    for (const b of byId('stageList').children) b.toggleAttribute('aria-current', b.dataset.id === selected);
    const actions = node('div','','releaseActions');
    const comparison = node('div');
    workspace.append(node('h2',stage.name), node('p',date(stage.created) + ' · ' + stage.count + ' files · ' + bytes(stage.bytes),'releaseMeta'));
    if (stage.status === 'ready') {
        workspace.append(node('code',stage.path),node('p','Use Source control for checkpoints. History and Trash are separate from live.'),previewPanel(stage));
        actions.append(link('Open editor',stage.editor), link('AI assistant',stage.assistant));
        const isolation = node('p','Check database settings before running staging code. This check reads local configuration only.');
        const preview = node('span');
        actions.append(button('Check database isolation',async ()=>{
            preview.replaceChildren();
            const check = await api('isolation',{id:stage.id});
            isolation.textContent = check.message;
            isolation.className = check.risk ? 'releaseWarning' : 'releaseMeta';
            if (stage.preview?.verified && !check.risk) preview.append(link('Open preview',stage.preview.url));
        }),preview);
        workspace.append(isolation);
        if (stage.preview?.verified) isolation.append(' Check isolation to open the verified preview.');
        actions.append(button('Compare changes', () => compare(stage,comparison),true));
    } else workspace.append(node('p','Interrupted workspace operation. Remove the incomplete copy before retrying.'));
    actions.append(button('Remove workspace', async () => {
        if (!confirm('Permanently remove this staging copy, its checkpoints, revisions and Trash? Live files and release backups stay intact.')) return;
        await api('remove',{id:stage.id,confirm:stage.id});
        await refresh();
        return 'Staging workspace removed.';
    }));
    workspace.append(actions,comparison);
}

async function refresh() {
    const data = await api('list');
    byId('liveFolder').textContent = data.live;
    const list = byId('stageList');
    list.replaceChildren();
    for (const stage of data.stages) {
        const choice = button(stage.name, () => displayStage(stage));
        choice.dataset.id = stage.id;
        choice.append(node('small',stage.status + ' · ' + date(stage.created)));
        list.append(choice);
    }
    if (!data.stages.length) list.append(node('p','No staging copies yet.'));
    displayStage(data.stages.find(stage => stage.id === selected) || data.stages[0]);
    byId('releaseRetention').textContent = 'Keep backups for the latest ' + data.keep + ' completed releases. Roll back newest first. Later edits block rollback.';
    const records = byId('releaseList');
    const recovery = byId('recoveryNotice');
    records.replaceChildren();
    recovery.hidden = !data.pending;
    byId('planStage').disabled = !!data.pending;
    recovery.replaceChildren(node('h2','Interrupted release'),node('p','Publishing is paused. Restore affected files from backup or cancel incomplete preparation.'));
    if (!data.releases.length) records.append(node('p','No releases yet.'));
    for (const record of data.releases) {
        const id = record.id;
        const row = node('div','','releaseRow');
        const details = node('div');
        const pending = data.pending === id;
        row.append(node('strong',record.status),node('span',record.name + (record.method === 'directory' ? ' · Static switch' : ' · Files') + ' · ' + date(record.created) + ' · ' + record.count + ' files · ' + id.slice(0,8)));
        if (record.retained && record.status !== 'preparing') row.append(button('Files', async () => {
            details.replaceChildren();
            showRows(details,(await api('details',{id})).rows);
        }));
        if (record.kept) row.append(node('small',record.kept + ' conflicts kept live'));
        if (record.attempted < record.count) row.append(node('small',record.attempted + ' replacements attempted'));
        if (pending || (!data.pending && id === data.latest && record.retained)) {
            row.append(button(pending ? 'Recover' : 'Roll back',async () => {
                const warning = record.status === 'preparing' ? 'Cancel incomplete release preparation?'
                    : record.method === 'directory' ? 'Switch back to the previous static site?'
                    : 'Restore affected files for release ' + id.slice(0,8) + '? Files added by this release will be removed.';
                if (!confirm(warning)) return;
                const result = await api('rollback',{id,confirm:id});
                if (result.switched) return location.reload();
                await refresh();
                return 'Recovery complete.';
            }));
        }
        (pending ? recovery : records).append(row,details);
    }
}

byId('planStage').onclick = () => run(async () => {
    snapshot = await api('plan');
    byId('planSummary').textContent = snapshot.count + ' files · ' + bytes(snapshot.estimate) + ' estimated for staging and the original copy'
        + (snapshot.free ? ' · ' + bytes(snapshot.free) + ' free' : '');
    byId('planPaths').replaceChildren(node('dt','Destination'), node('dd',snapshot.destination),node('dt','Snapshot'),node('dd',snapshot.revision));
    const skipped = byId('planSkips');
    skipped.replaceChildren();
    pages(skipped, snapshot.skipped, path => node('li',path), 'ul');
    plan.hidden = false;
    plan.querySelector('input').focus();
});
byId('cancelStage').onclick = () => { plan.hidden = true; };
byId('createStage').onsubmit = event => {
    event.preventDefault();
    const form = event.currentTarget;
    void run(async () => {
        const {id,revision} = snapshot;
        await api('create',{id,revision,name:form.elements.namedItem('name').value});
        form.reset();
        plan.hidden = true;
        selected = id;
        await refresh();
        return 'Staging workspace created.';
    });
};
startProfile();
startSettingsDrawer();
startProjectNotes();
void run(refresh);
