import { byId, fail, fileEvents, notify, request } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { hidePanel, showPanel } from '../../../Shared/Scripts/panels.js';
import { lineDiff, renderDiff } from '../../SourceControl/Scripts/diff.js';
import { decodeContent } from './encoding.js';

const panel = byId('editorWorkflow');
const body = byId('editorWorkflowBody');
panel.addEventListener('close', () => body.replaceChildren());

function element(tag, text) {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    return node;
}

export function workflow(title) {
    hidePanel(panel);
    byId('editorWorkflowTitle').textContent = title;
    body.replaceChildren();
    return body;
}
export function openWorkflow(trigger) {
    const menu = trigger?.closest('#explorerMoreMenu');
    if (menu?.matches(':popover-open')) menu.hidePopover();
    showPanel(panel, menu ? byId('explorerMore') : trigger);
}
export function closeWorkflow() { hidePanel(panel); }

function reviewDiff(parent, title, before, after) {
    const section = element('section');
    section.className = 'editorReviewDiff';
    section.append(element('h3', title));
    if (before === after) section.append(element('p', 'No text changes.'));
    else renderDiff(section, before, after);
    parent.append(section);
}

function edits(base, next) {
    const changes = [];
    let offset = 0, change;
    for (const {type,text} of lineDiff(base, next)) {
        if (type === ' ') { offset += text.length; change = undefined; continue; }
        if (!change) {
            change = {start:offset, end:offset, text:''};
            changes.push(change);
        }
        if (type === '-') change.end = offset += text.length;
        else change.text += text;
    }
    return changes;
}

// Merge only changes whose base ranges are independent. Ambiguous edits stay manual.
export function mergeText(base, draft, disk) {
    if (draft === disk || base === disk) return draft;
    if (base === draft) return disk;
    const changes = [...edits(base, draft), ...edits(base, disk)].sort((a,b) => a.start - b.start || a.end - b.end);
    let offset = 0, previous;
    const merged = [];
    for (const change of changes) {
        if (previous && (change.start < offset || change.start === previous.start)) {
            if (change.start === previous.start && change.end === previous.end && change.text === previous.text) continue;
            return null;
        }
        merged.push(base.slice(offset,change.start),change.text);
        offset = change.end;
        previous = change;
    }
    return [...merged,base.slice(offset)].join('');
}

function choose(title, trigger, build, action, result) {
    return new Promise(resolve => {
        const content = workflow(title);
        const form = element('form');
        build(form);
        const button = element('button', action);
        button.className = 'primary';
        button.type = 'submit';
        form.append(button);
        content.append(form);
        let accepted = null;
        panel.addEventListener('closing', () => resolve(accepted), {once:true});
        form.onsubmit = event => {
            event.preventDefault();
            accepted = result();
            closeWorkflow();
        };
        openWorkflow(trigger);
    });
}

const batchButton = byId('reviewPublish');
const batchRequest = (operation, data, params = {}) => request(routeUrl('files', {operation,...params}),data);
let busy = false;
batchButton.onclick = () => openBatch(batchButton);

export async function openBatch(trigger = batchButton) {
    if (busy) return;
    const content = workflow('Review & Publish');
    const view = element('div');
    view.append(element('p','Loading publish queue…'));
    content.append(view);
    openWorkflow(trigger);
    const update = result => {
        if (view.isConnected) render(result);
    };
    function command(label, action, primary = false) {
        const button = element('button',label);
        button.type = 'button';
        if (primary) button.className = 'primary';
        button.onclick = async () => {
            if (busy) return;
            busy = true;
            button.disabled = true;
            try { await action(); }
            catch (error) { fail(error); }
            finally { busy = false; button.disabled = false; }
        };
        return button;
    }
    function render({queue,history,recoveryConflicts}) {
        view.replaceChildren();
        const project = document.body.dataset.projectName;
        if (project) view.append(element('p',project + ' · ' + (document.body.dataset.saveMode === 'review' ? 'Live · ' : 'Local · ')
            + document.body.dataset.workspaceRoot));
        if (recoveryConflicts?.length) {
            view.append(element('p','Interrupted batch recovery preserved external edits to ' + recoveryConflicts.join(', ') + '. Check these files before publishing again.'));
        }
        view.append(element('h3','Staged changes (' + queue.length + ')'));
        if (!queue.length) view.append(element('p','No staged changes.'));
        for (const item of queue) {
            const row = element('section');
            row.className = 'publishEntry';
            row.append(element('strong',item.id),element('p',
                (item.kind === 'upload' ? 'New upload' : item.before === null ? 'New text file' : 'Text edit')
                + ' · ' + new Intl.NumberFormat().format(item.bytes) + ' bytes'));
            if (item.kind === 'text') {
                const preview = element('div');
                row.append(command('Review diff', async () => {
                    const data = await batchRequest('publish_preview',null,{token:item.token});
                    const base = decodeContent(data.base);
                    const draft = decodeContent(data.content);
                    preview.replaceChildren();
                    if (data.conflict) {
                        preview.append(element('p','The live file has changed since this draft was staged.'));
                    }
                    preview.append(command(data.conflict ? 'Compare & Merge' : 'Open staged edit', () => {
                        closeWorkflow();
                        fileEvents.dispatchEvent(new CustomEvent('batchmerge',{detail:{item,base,draft}}));
                    }));
                    if (base.encoding !== draft.encoding) preview.append(element('p','Encoding: ' + base.encoding + ' → ' + draft.encoding));
                    reviewDiff(preview,'Changes to publish',base.text,draft.text);
                }),preview);
            }
            row.append(command('Remove from queue', async () => {
                update(await batchRequest('discard_staged',{token:item.token}));
                fileEvents.dispatchEvent(new CustomEvent('batchdiscard',{detail:item}));
            }));
            view.append(row);
        }
        if (queue.length) {
            view.append(command(document.body.dataset.saveMode === 'review' ? 'Publish to live site' : 'Apply reviewed batch',async () => {
                const result = await batchRequest('publish_batch',{reviewed:queue.map(item => item.token).join(',')});
                if (result.conflict) {
                    notify('Live file changed: ' + result.conflict + '. Open its review to resolve the conflict.',true);
                    const item = queue.find(item => item.id === result.conflict);
                    if (item?.kind === 'text') {
                        const data = await batchRequest('publish_preview',null,{token:item.token});
                        closeWorkflow();
                        fileEvents.dispatchEvent(new CustomEvent('batchmerge',{detail:{item,base:decodeContent(data.base),draft:decodeContent(data.content)}}));
                    }
                    return;
                }
                update(result);
                fileEvents.dispatchEvent(new CustomEvent('batchpublished',{detail:result.published}));
                notify('Batch published.');
            },true));
        }
        if (!history.length) return;
        view.append(element('h3','Recent published batches'));
        for (const batch of history) {
            const row = element('section');
            row.className = 'publishEntry';
            const details = element('details');
            details.append(element('summary',new Date(batch.at * 1000).toLocaleString() + ' · ' + batch.files.length + ' files'));
            const list = element('ul');
            for (const path of batch.files) list.append(element('li',path));
            details.append(list);
            row.append(details);
            if (batch.rolledBack) row.append(element('p','Rolled back'));
            else {
                const confirmation = element('div');
                row.append(command('Roll back batch', () => {
                    confirmation.replaceChildren(element('p','Restore the previous versions and remove files created by this batch?'),
                        command('Confirm rollback',async () => {
                            const result = await batchRequest('rollback_batch',{batch:batch.id});
                            if (result.conflict) return notify('Rollback blocked because this file changed: ' + result.conflict,true);
                            update(result);
                            fileEvents.dispatchEvent(new CustomEvent('batchrestored',{detail:result.restored}));
                            notify('Batch rolled back.');
                        },true));
                }),confirmation);
            }
            view.append(row);
        }
    }
    try {
        const result = await batchRequest('publish_queue');
        update(result);
    } catch (error) {
        if (view.isConnected) view.replaceChildren(element('p',error.message),command('Refresh queue',() => {
            busy = false;
            return openBatch(trigger);
        }));
    }
}

export function resolveConflict(snapshot, disk, trigger) {
    const proposed = mergeText(snapshot.base, snapshot.text, disk.text);
    const label = element('label', 'Merged text');
    const result = element('textarea');
    result.rows = 9;
    result.spellcheck = false;
    result.value = proposed ?? snapshot.text;
    label.append(result);
    return choose('Compare & Merge', trigger, form => {
        form.append(element('p', snapshot.id + ' changed on disk.'));
        reviewDiff(form, 'Original → Disk', snapshot.base, disk.text);
        reviewDiff(form, 'Original → Your draft', snapshot.base, snapshot.text);
        form.append(element('p', proposed === null ? 'Some changes overlap. Edit the merged text using the comparisons above.' :
            'Non-overlapping changes were combined. Review the merged text.'));
        if (disk.encoding !== snapshot.baseEncoding) {
            form.append(element('p', 'Disk encoding changed to ' + disk.encoding + '. The merged edit uses ' + snapshot.encoding + '.'));
        }
        const useDisk = element('button', 'Use disk text');
        useDisk.type = 'button';
        useDisk.onclick = () => { result.value = disk.text; result.focus(); };
        const useDraft = element('button', 'Use draft text');
        useDraft.type = 'button';
        useDraft.onclick = () => { result.value = snapshot.text; result.focus(); };
        form.append(label, useDisk, useDraft);
    }, 'Apply merge to editor', () => result.value);
}
