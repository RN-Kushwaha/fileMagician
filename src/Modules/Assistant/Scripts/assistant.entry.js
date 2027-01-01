import { byId, request } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { startProfile } from '../../Auth/Scripts/profile.js';
import { startUpdates } from '../../../Shared/Scripts/updates.js';
import { startSettingsDrawer } from '../../../Shared/Scripts/systemView.js';
import { renderDiff } from '../../SourceControl/Scripts/diff.js';

const api = (action, data = {}) => request(routeUrl('assistant'),{action,...data});
const stage = JSON.parse(document.body.dataset.routeConfig).stage;
const status = byId('aiStatus'), controls = byId('aiControls'), review = byId('aiReview');
const provider = byId('aiProvider'), model = byId('aiModelId'), key = byId('aiKey');
const mode = byId('aiMode'), prompt = byId('aiPrompt'), files = byId('aiFiles');
const selection = [], names = {openai:'OpenAI',openrouter:'OpenRouter',gemini:'Gemini'};
let settings = {}, folder = '/', entries = [], busy = false;

function node(tag, text = '', className = '') {
    return Object.assign(document.createElement(tag),{textContent:text,className});
}

async function run(work) {
    if (busy) return;
    busy = true;
    status.removeAttribute('data-error');
    status.textContent = 'Working…';
    controls.setAttribute('aria-busy','true');
    controls.inert = true;
    try {
        const message = await work();
        status.textContent = typeof message === 'string' ? message : '';
    } catch (error) {
        status.dataset.error = '';
        status.textContent = error.message;
        status.scrollIntoView({block:'nearest'});
    } finally {
        controls.inert = false;
        controls.removeAttribute('aria-busy');
        busy = false;
    }
}

function button(label, work, primary = false) {
    const b = node('button',label,primary ? 'primary' : '');
    b.type = 'button';
    b.onclick = () => run(work);
    return b;
}

function invalidate() { review.replaceChildren(); }

function syncKey() {
    const same = settings.provider === provider.value;
    key.value = '';
    key.required = !same;
    key.placeholder = same ? 'Leave blank to keep saved key' : 'Enter a new key';
}

function connection(profile) {
    settings = profile;
    invalidate();
    byId('aiModel').textContent = settings.provider ? names[profile.provider] + ' · ' + profile.model : 'Connect a provider';
    byId('aiSettings').open = !settings.provider;
    byId('aiRemove').hidden = !settings.provider;
    byId('aiPreview').disabled = !settings.provider;
    provider.value = settings.provider || 'openai';
    model.value = settings.model || '';
    syncKey();
}

byId('aiConnection').oninput = invalidate;
provider.onchange = () => { invalidate(); syncKey(); model.value = provider.value === settings.provider ? settings.model : ''; };
byId('aiConnection').onsubmit = event => {
    event.preventDefault();
    void run(async () => {
        if (settings.provider && (key.value || provider.value !== settings.provider)
            && !confirm('Replace the saved key for this project and all its staging copies?')) return;
        const data = {provider:provider.value,model:model.value,key:key.value,version:settings.version || '',confirm:stage};
        key.value = '';
        connection(await api('configure',data));
        return 'Provider saved. Check the model and request before sending.';
    });
};
byId('aiRemove').onclick = () => run(async () => {
    if (!confirm('Remove this project’s saved provider key and model?')) return;
    connection(await api('remove',{confirm:stage,version:settings.version}));
    return 'Connection removed.';
});

async function browse(path) {
    entries = await api('browse',{folder:path});
    folder = path;
    byId('aiFolder').textContent = path;
    byId('aiUp').disabled = folder === '/';
    byId('aiAdd').disabled = !entries.length;
    files.replaceChildren(...entries.map((entry,i) => new Option(entry.text + (entry.children ? '/' : ''), String(i))));
    if (!entries.length) files.append(new Option('No eligible files or folders'));
}

function drawSelection() {
    invalidate();
    const target = byId('aiSelection');
    target.replaceChildren();
    for (const item of selection) {
        const row = node('div','','releaseRow');
        row.append(node('span',item.path));
        if (item.access === 'new') row.append(node('small','New file'));
        else {
            const access = node('select');
            access.append(new Option('Read only','read'),new Option('Allow edits','edit'));
            access.value = mode.value === 'explain' ? 'read' : item.access;
            access.disabled = mode.value === 'explain';
            access.setAttribute('aria-label','Access for ' + item.path);
            access.onchange = () => { item.access = access.value; invalidate(); };
            row.append(access);
            for (const [field,title] of [['start','First line'],['end','Last line']]) {
                const label = node('label',title);
                const input = Object.assign(node('input'),{type:'number',min:'1',placeholder:field === 'end' ? 'End' : '1',value:item[field] ?? ''});
                input.oninput = () => {
                    item[field] = input.value ? Number(input.value) : field === 'start' ? 1 : null;
                    invalidate();
                };
                label.append(input);
                row.append(label);
            }
        }
        row.append(button('Remove',()=>{ selection.splice(selection.indexOf(item),1); drawSelection(); }));
        target.append(row);
    }
}

function add(path,access) {
    if (selection.length === 8 || selection.some(item=>item.path === path)) throw new Error('Select up to eight distinct files.');
    selection.push({path,access,start:1,end:null});
    drawSelection();
}

byId('aiUp').onclick = () => run(()=>browse(folder.split('/').slice(0,-1).join('/') || '/'));
byId('aiAdd').onclick = () => run(()=>{
    const item = entries[Number(files.value)];
    if (item.children) return browse(item.id);
    add(item.id,mode.value === 'explain' ? 'read' : 'edit');
});
byId('aiCreate').onclick = () => run(()=>{
    const name = byId('aiNew').value.trim();
    if (!name || /[\\/]/.test(name)) throw new Error('Enter a filename in the current folder.');
    mode.value = 'propose';
    add((folder === '/' ? '' : folder + '/') + name,'new');
    byId('aiNew').value = '';
});
prompt.oninput = invalidate;
mode.onchange = drawSelection;

function excerpt(file) {
    return file.path + (file.access === 'new' ? ' · new file' : ' · lines ' + file.start + '–' + (file.end ?? 'end'));
}

byId('aiPreview').onclick = () => run(async ()=>{
    invalidate();
    if (provider.value !== settings.provider || model.value.trim() !== settings.model || key.value) {
        throw new Error('Save the changed provider settings before previewing.');
    }
    const fields = {mode:mode.value,prompt:prompt.value,selection:JSON.stringify(selection)};
    const draft = await api('preview',fields);
    review.append(node('h2','Review before sending'),node('p',names[draft.provider] + ' · ' + draft.model + ' · ' + draft.bytes + ' text bytes · Single use, expires in 10 minutes'));
    for (const file of draft.context) review.append(node('strong',excerpt(file) + ' · ' + file.access),node('pre',file.excerpt));
    const raw = node('details');
    raw.append(node('summary','Exact instructions and input'),node('pre',draft.instructions),node('pre',draft.input));
    const send = button('Send to ' + names[draft.provider], async ()=>{
        invalidate();
        byId('aiResult').hidden = true;
        status.textContent = 'Waiting for ' + names[draft.provider] + '…';
        try {
            const response = await api('send',{...fields,confirm:draft.digest});
            show(response);
            historyList(response.history);
        } catch (error) {
            await loadHistory().catch(()=>{ /* Preserve the provider error. */ });
            throw error;
        }
    },true);
    review.append(raw,send);
    review.scrollIntoView({block:'nearest'});
});

function show(record) {
    const result = byId('aiResult');
    result.hidden = false;
    const usage = record.usage;
    const expired = record.status === 'proposed' && Date.now() > (record.created + 86400)*1000;
    const editable = record.status === 'proposed' && !expired;
    result.replaceChildren(node('h2',record.status === 'proposed' ? 'Review proposed changes' : 'Request · ' + record.status),
        node('p',names[record.provider] + ' · ' + record.model + ' · ' + (usage?.input != null || usage?.output != null
            ? (usage.input ?? '—') + ' input tokens · ' + (usage.output ?? '—') + ' output tokens' : 'Token usage unavailable')));
    const sent = node('details');
    sent.append(node('summary','Request and context'),node('pre',record.prompt));
    for (const file of record.files) sent.append(node('strong',excerpt(file)),node('pre',file.excerpt));
    result.append(sent,node('pre',record.explanation || 'No completed response. Check staging and checkpoints before retrying.'));
    const approved = new Set();
    const apply = button('Apply selected to staging',async ()=>{
        if (!confirm('Apply ' + approved.size + ' selected edits to staging and create a checkpoint? Live files stay unchanged.')) return;
        const applied = await api('apply',{id:record.id,confirm:record.id,approved:JSON.stringify([...approved])});
        show(applied);
        historyList(applied.history);
        invalidate();
        if (record.files.some(file=>file.access === 'new' && approved.has(file.file))) {
            try { await browse(folder); }
            catch { return 'Staging updated. Refresh to see the new files.'; }
        }
        return 'Staging updated. Review the checkpoint and test your changes before publishing.';
    },true);
    apply.disabled = true;
    for (const edit of record.edits) {
        const file = record.files[edit.file-1];
        const block = node('div','','aiEdit');
        const label = node('label');
        const check = Object.assign(node('input'),{type:'checkbox',disabled:!editable,checked:record.applied?.includes(file.path) ?? false});
        check.onchange = ()=>{
            if (check.checked) approved.add(edit.file);
            else approved.delete(edit.file);
            apply.disabled = !approved.size;
        };
        label.append(check,node('span',excerpt(file)));
        const sides = node('div','','aiSides');
        for (const [title,text] of [['Current at request',file.excerpt],['Proposed',edit.text]]) {
            const side = node('div');
            side.append(node('p',title),node('pre',text || '(empty)'));
            sides.append(side);
        }
        const diff = node('div','','releaseDiff');
        renderDiff(diff,file.excerpt,edit.text);
        block.append(label,sides,diff);
        result.append(block);
    }
    if (expired) result.append(node('p','This proposal has expired. Request a new review before applying changes.'));
    if (editable) result.append(node('p','Review generated code before running it. Only checked edits will be applied. Unchecked edits will be discarded.'),apply);
    if (record.checkpoint) result.append(Object.assign(node('a','View checkpoints · ' + record.checkpoint.slice(0,10)),{href:routeUrl('manager',{panel:'source'})}));
    result.scrollIntoView({block:'start'});
}

function historyList(rows) {
    const list = byId('aiHistory');
    list.replaceChildren();
    if (!rows.length) list.append(node('p','No requests yet.'));
    for (const row of rows) {
        const line = node('div','','releaseRow');
        line.append(button(new Date(row.created*1000).toLocaleString() + ' · ' + row.mode,async ()=>show(await api('details',{id:row.id}))),
            node('span',row.model),node('strong',row.status));
        list.append(line);
    }
}
async function loadHistory() { historyList((await api('status')).history); }

startProfile();
startUpdates();
startSettingsDrawer();
void run(async ()=>{
    const data = await api('status');
    connection(data.settings);
    historyList(data.history);
    for (const task of data.tasks) {
        byId('aiTasks').hidden = false;
        const args = JSON.stringify(task.args);
        byId('aiCommands').append(node('pre',args),button('Run ' + task.name,async ()=>{
            if (!confirm('Execute this local command in staging with your account permissions?\n' + args)) return;
            byId('aiOutput').textContent = 'Running…';
            try {
                const result = await api('task',{id:task.id,confirm:stage});
                byId('aiOutput').textContent = 'Exit ' + result.code + '\n' + result.output;
            } catch (error) { byId('aiOutput').textContent = ''; throw error; }
        }));
    }
    await browse('/');
});
