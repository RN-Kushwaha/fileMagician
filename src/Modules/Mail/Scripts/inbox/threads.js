import { senderOptions } from '../templates/senderOptions.js';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';

function node(tag,text) {
    const element = document.createElement(tag);
    element.textContent = text;
    return element;
}

export function mountThreads() {
    const panel = byId('mailThreads');
    const search = byId('mailThreadSearch');
    const status = byId('mailThreadStatus');
    const list = byId('mailThreadList');
    const move = byId('mailMoveThreads');
    const detail = byId('mailThreadDetail');
    const metadata = byId('mailThreadMetadata');
    const reply = byId('mailThreadReply');
    const templates = byId('mailSavedReply');
    const forward = byId('mailThreadForward');
    let activeThread;
    let folder = '', page = 1, selected = '', revision = 0;
    const url = params => routeUrl('formInbox',{view:'threads',folder,...params});
    const field = (form,key) => form.elements.namedItem(key);

    async function open(id) {
        const current = ++revision;
        try {
            const thread = await request(url({id}));
            if (current !== revision) return;
            selected = thread.id;
            activeThread = thread;
            const compose = selected === 'compose';
            forward.hidden = compose || !thread.writable;
            detail.hidden = false;
            byId('mailThreadTitle').textContent = compose ? 'Compose message' : thread.record.form + ' · ' + thread.id;
            byId('mailThreadAnswers').replaceChildren(...thread.record.answers.flatMap(answer =>
                [node('dt',answer.label),node('dd',answer.value)]));
            byId('mailThreadSource').textContent = [thread.record.page,thread.record.received,thread.record.department,...(thread.record.tags || [])].filter(Boolean).join(' · ');
            const incoming = Object.values(thread.metadata.incoming);
            byId('mailThreadIncoming').replaceChildren(...(incoming.length ? incoming.map(item =>
                node('li',[item.account,item.date,item.from,item.subject,item.text].filter(Boolean).join(' · '))) : [node('li','No matched replies.')]));
            byId('mailThreadHistory').replaceChildren(...thread.jobs.map(job =>
                node('li',job.state + ' · ' + job.subject + ' · ' + job.to + ' · ' + job.detail)));
            field(metadata,'starred').checked = thread.metadata.starred;
            for (const key of ['folder','notes','assignee','labels','priority','status']) field(metadata,key).value = thread.metadata[key];
            reply.reset();
            field(reply,'to').value = thread.record.replyAddress || '';
            field(reply,'subject').value = compose ? '' : ('Re: ' + thread.record.form).slice(0,240);
            field(reply,'text').value = thread.metadata.draft;
            for (const [key,value] of Object.entries(thread.metadata.envelope)) field(reply,key).value = value;
            metadata.hidden = compose || !thread.writable;
            reply.hidden = !thread.writable;
            if (thread.writable) {
                templates.replaceChildren(new Option('Choose a saved email template',''));
                const result = await request(routeUrl('formInbox',{view:'templates',folder}));
                if (current === revision) templates.append(...result.templates.map(item => new Option(item.name,item.id)));
            }
        } catch (error) {
            if (current === revision) status.textContent = error.message;
        }
    }

    byId('mailCompose').onclick = () => open('compose');
    byId('mailThreadExport').onclick = async () => {
        const id = selected;
        const path = folder;
        try {
            const {record,metadata,jobs} = await request(url({id}));
            if (path !== folder || id !== selected) return;
            const link = document.createElement('a');
            link.download = 'conversation-' + id + '.json';
            link.href = URL.createObjectURL(new Blob([JSON.stringify({id,record,metadata,jobs},null,2)],{type:'application/json'}));
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href),30000);
        } catch (error) { status.textContent = error.message; }
    };
    forward.onclick = () => {
        const {record,id} = activeThread;
        if (field(reply,'text').value && !confirm('Replace the message with the submitted answers?')) return;
        reply.reset();
        field(reply,'subject').value = ('Fwd: ' + record.form).slice(0,240);
        field(reply,'text').value = ['Forwarded submission ' + id,...record.answers.map(item => item.label + ': ' + item.value)].join('\n');
        field(reply,'to').focus();
        status.textContent = 'Review the submitted answers and choose a recipient. Internal notes are excluded.';
    };
    byId('mailInsertReply').onclick = async () => {
        if (!templates.value) { status.textContent = 'Choose a saved email template.'; return; }
        const current = revision;
        try {
            const result = await request(url(),{action:'template',id:selected,template:templates.value});
            if (current !== revision || field(reply,'text').value && !confirm('Replace the subject and message with this template?')) return;
            field(reply,'text').value = result.text;
            field(reply,'format').value = 'text';
            field(reply,'subject').value = result.subject;
            field(reply,'confirmLive').checked = false;
            status.textContent = result.warnings.join(' ') || 'Review the rendered text before sending.';
        } catch (error) { status.textContent = error.message; }
    };

    async function load() {
        const current = ++revision;
        try {
            const result = await request(url({mailFolder:field(search,'mailFolder').value,q:field(search,'q').value,page}));
            if (current !== revision) return;
            page = result.page;
            move.hidden = !result.writable || !result.items.length;
            list.replaceChildren(...result.items.map(thread => {
                const item = document.createElement('li');
                const button = node('button',(thread.starred ? '★ ' : '') + thread.form + ' · ' + thread.id);
                button.type = 'button';
                button.onclick = () => open(thread.id);
                if (result.writable) {
                    const check = document.createElement('input');
                    check.type = 'checkbox';
                    check.value = thread.id;
                    check.setAttribute('aria-label','Select ' + thread.id);
                    item.append(check);
                }
                item.append(button,node('span',' · ' + thread.status + ' · ' + thread.priority));
                return item;
            }));
            status.textContent = result.items.length ? '' : 'No conversations.';
            byId('mailThreadPrevious').disabled = page <= 1;
            byId('mailThreadNext').disabled = !result.more;
        } catch (error) {
            if (current === revision) status.textContent = error.message;
        }
    }

    async function save(changes) {
        if (!selected) return;
        try {
            await request(url(),{id:selected,action:'save',...changes});
            await load();
            status.textContent = 'Conversation saved.';
            return true;
        } catch (error) {
            status.textContent = error.message;
        }
    }

    move.onsubmit = async event => {
        event.preventDefault();
        const ids = [...list.querySelectorAll('input:checked')].map(input => input.value);
        if (!ids.length) { status.textContent = 'Select conversations to move.'; return; }
        try {
            const result = await request(url(),{action:'move',ids:ids.join(','),destination:field(move,'destination').value});
            if (ids.includes(selected)) { detail.hidden = true; selected = ''; }
            await load();
            status.textContent = result.notice;
        } catch (error) { status.textContent = error.message; }
    };
    search.onsubmit = event => { event.preventDefault(); page = 1; void load(); };
    byId('mailThreadPrevious').onclick = () => { --page; void load(); };
    byId('mailThreadNext').onclick = () => { ++page; void load(); };
    metadata.onsubmit = event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(metadata));
        void save({starred:'0',...data});
    };
    byId('mailSaveThreadDraft').onclick = () => {
        const draft = {draft:field(reply,'text').value};
        for (const key of ['to','subject','signature','format','reference']) draft[key] = field(reply,key).value;
        void save(draft);
    };
    byId('mailClearThreadDraft').onclick = async () => {
        const id = selected;
        if (confirm('Clear the saved draft and reset this message?') && await save({draft:''}) && id === selected) await open(id);
    };
    reply.onsubmit = async event => {
        event.preventDefault();
        if (!selected) return;
        const {file,...data} = Object.fromEntries(new FormData(reply));
        if (data.scheduled) data.scheduled = new Date(data.scheduled).toISOString();
        const buttons = [...reply.querySelectorAll('button')];
        buttons.forEach(button => { button.disabled = true; });
        try {
            const id = selected;
            const endpoint = url();
            if (file.size > 65536) throw new Error('Choose an attachment up to 64 KiB.');
            if (file.size) {
                data.attachmentName = file.name;
                data.attachmentBytes = btoa(Array.from(new Uint8Array(await file.arrayBuffer()),byte => String.fromCharCode(byte)).join(''));
            }
            if (id !== selected || endpoint !== url()) return;
            const result = await request(endpoint,{id,action:'send',...data});
            if (id !== selected || endpoint !== url()) return;
            await open(id);
            status.textContent = result.notice;
        } catch (error) {
            status.textContent = error.message;
        } finally {
            field(reply,'confirmLive').checked = false;
            buttons.forEach(button => { button.disabled = false; });
        }
    };
    panel.ontoggle = () => { if (panel.open) void load(); };
    return (path,settings) => {
        if (path !== folder) {
            ++revision;
            page = 1;
            selected = '';
            activeThread = null;
            reply.reset();
            list.replaceChildren();
            move.hidden = true;
            detail.hidden = true;
        }
        folder = path;
        byId('mailCompose').hidden = !settings.writable;
        senderOptions(reply,settings);
        if (panel.open) void load();
    };
}
