import { mountRecipients } from './recipients.js';
import { mountComposer } from './composer.js';
import { mailDetail } from '../navigation.js';
import { mountInbox } from './inboxTable.js';
import { senderOptions } from '../templates/senderOptions.js';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';

function node(tag,text) {
    const element = document.createElement(tag);
    element.textContent = text;
    return element;
}

export function mountThreads() {
    const inbox = mountInbox(open,showEmail);
    const reader = byId('mailReader');
    const status = byId('mailThreadStatus');
    const detail = byId('mailThreadDetail');
    const metadata = byId('mailThreadMetadata');
    const reply = byId('mailThreadReply');
    const composer = mountComposer(reply,status);
    const recipients = mountRecipients(reply,status);
    const templates = byId('mailSavedReply');
    const forward = byId('mailThreadForward');
    let activeThread, email, forwarding = false;
    const dirty = new Set();
    let writable = false;
    let folder = '', selected = '', revision = 0;
    const url = params => routeUrl('formInbox',{view:'threads',folder,...params});
    const field = (form,key) => form.elements.namedItem(key);

    function toggleReader(visible, reload = true) {
        byId('mailInbox').hidden = visible;
        byId('mailCompose').hidden = visible || !writable;
        byId('mailReaderActions').hidden = reader.hidden = !visible;
        status.textContent = '';
        if (!visible && reload) void inbox.load();
    }

    function read(compose,remote,canEdit) {
        dirty.clear();
        forwarding = false;
        if (reader.hidden || compose !== byId('mailThreadTitle').hidden) {
            mailDetail(reader,toggleReader,compose ? 'Compose message' : 'Conversation');
        }
        toggleReader(true);
        byId('mailThreadTitle').hidden = compose;
        detail.hidden = remote;
        byId('mailboxMessage').hidden = !remote;
        byId('mailboxDownload').hidden = !remote;
        byId('mailThreadExport').hidden = compose || remote;
        byId('mailOrganize').hidden = compose || remote || !canEdit;
        forward.hidden = byId('mailReply').hidden = compose || !canEdit;
        reply.hidden = !compose || !canEdit;
        metadata.hidden = true;
        status.textContent = '';
        if (!compose) byId('mailBack').focus();
        reader.closest('main').scrollTop = 0;
    }

    function showEmail(message) {
        if (reader.hidden && dirty.size && !confirm('Discard unsaved changes and open this message?')) return;
        ++revision;
        const bytes = Uint8Array.from(atob(message.eml),value => value.charCodeAt(0));
        email = message;
        byId('mailboxMessageSubject').textContent = message.subject || 'No subject';
        byId('mailboxMessageFrom').textContent = [message.from,message.date].filter(Boolean).join(' · ');
        byId('mailboxRaw').textContent = email.text || 'No readable body. Download the original EML to inspect it.';
        forward.disabled = !email.text || email.text.length > 31000;
        byId('mailboxDownload').onclick = () => {
            const link = document.createElement('a');
            link.download = 'mailbox-message.eml';
            link.href = URL.createObjectURL(new Blob([bytes],{type:'message/rfc822'}));
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href),30000);
        };
        read(false,true,true);
    }

    async function open(id,initial) {
        if (reader.hidden && dirty.size) {
            if (selected === id && !initial) {
                mailDetail(reader,toggleReader,id === 'compose' ? 'Compose message' : 'Conversation');
                toggleReader(true);
                return;
            }
            if (!confirm('Discard unsaved changes and open this message?')) return;
        }
        const current = ++revision;
        status.textContent = 'Opening message…';
        try {
            const thread = await request(url({id}));
            if (current !== revision) return;
            selected = thread.id;
            activeThread = thread;
            email = null;
            forward.disabled = false;
            const compose = selected === 'compose';
            byId('mailThreadContext').hidden = compose;
            byId('mailThreadDelivery').hidden = !thread.jobs.length;
            read(compose,false,thread.writable);
            byId('mailWriteTitle').hidden = compose;
            byId('mailWriteTitle').textContent = 'Reply';
            const subject = thread.record.answers.find(answer => answer.name === 'subject')?.value || thread.record.form;
            byId('mailThreadTitle').textContent = compose ? 'Compose message' : subject;
            byId('mailThreadAnswers').replaceChildren(...thread.record.answers.flatMap(answer =>
                [node('dt',answer.label),node('dd',answer.value)]));
            const date = new Date(thread.record.received);
            byId('mailThreadSource').textContent = [thread.record.replyAddress,thread.record.page,
                isNaN(date) ? '' : date.toLocaleString(),thread.record.department,...(thread.record.tags || []),thread.id].filter(Boolean).join(' · ');
            const incoming = Object.values(thread.metadata.incoming);
            byId('mailMatched').hidden = !incoming.length;
            byId('mailThreadIncoming').replaceChildren(...incoming.map(item =>
                node('li',[item.account,item.date,item.from,item.subject,item.text].filter(Boolean).join(' · '))));
            byId('mailThreadHistory').replaceChildren(...thread.jobs.map(job =>
                node('li',job.state + ' · ' + job.subject + ' · ' + job.to + (job.cc ? ' · Cc ' + job.cc : '') + ' · ' + job.detail)));
            field(metadata,'starred').checked = thread.metadata.starred;
            for (const key of ['folder','notes','assignee','labels','priority','status']) field(metadata,key).value = thread.metadata[key];
            reply.reset();
            field(reply,'to').value = thread.record.replyAddress || '';
            field(reply,'subject').value = compose ? '' : ('Re: ' + subject).slice(0,240);
            field(reply,'text').value = thread.metadata.draft;
            if (thread.metadata.draft && !thread.metadata.envelope.format) field(reply,'format').value = 'text';
            for (const [key,value] of Object.entries(thread.metadata.envelope)) field(reply,key).value = value;
            if (initial) {
                reply.reset();
                for (const [key,value] of Object.entries(initial)) field(reply,key).value = value;
                field(reply,'format').value = 'text';
                status.textContent = 'Review the recipient and outgoing connection. Only plain text is included. Attachments and rich content are omitted.';
                dirty.add(reply);
            }
            field(reply,'reference').onchange?.();
            composer.reset();
            recipients.reset();
            if (compose) field(reply,'to').focus();
            if (thread.writable) {
                byId('mailQuickReply').hidden = true;
                templates.replaceChildren(new Option('Choose a saved email template',''));
                const result = await request(routeUrl('formInbox',{view:'templates',folder}));
                if (current !== revision) return;
                byId('mailQuickReply').hidden = !result.templates.length;
                templates.append(...result.templates.map(item => new Option(item.name,item.id)));
            }
        } catch (error) {
            if (current === revision) status.textContent = error.message;
        }
    }

    byId('mailCompose').onclick = () => open('compose');
    byId('mailCreate').onclick = () => {
        document.querySelector('[data-mail-view=conversations]').click();
        if (reader.hidden) void open('compose');
        else if (!email && selected === 'compose') composer.focus();
        else if (!dirty.size || confirm('Discard unsaved changes and compose a new message?')) void open('compose');
    };
    reader.oninput = event => { dirty.add(event.target.closest('form')); };
    function back() {
        if (dirty.size && !confirm('Discard unsaved changes and return to the inbox?')) return;
        ++revision;
        email = activeThread = null;
        selected = '';
        status.textContent = '';
        dirty.clear();
        toggleReader(false);
        mailDetail(reader,null);
        return true;
    }
    byId('mailOrganize').onclick = () => {
        metadata.hidden = false;
        metadata.querySelector('input').focus();
    };
    byId('mailReply').onclick = () => {
        if (email) {
            const address = email.from.match(/^[^<>,]*<([^<>]+)>$/)?.[1] || email.from;
            void open('compose',{subject:'Re: ' + email.subject,to:/^[^@,\s<>]+@[^@,\s<>]+$/.test(address) ? address : ''});
            return;
        }
        if (forwarding) {
            if (confirm('Discard the forward and reopen your reply?')) void open(selected).then(() => {
                reply.hidden = false;
                composer.focus();
            });
            return;
        }
        reply.hidden = false;
        composer.focus();
    };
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
        if (email) {
            void open('compose',{subject:'Fwd: ' + email.subject,text:'Forwarded message from ' + email.from + '\n\n' + email.text});
            return;
        }
        const {record,id} = activeThread;
        composer.sync();
        if (field(reply,'text').value && !confirm('Replace the message with the submitted answers?')) return;
        reply.hidden = false;
        dirty.add(reply);
        forwarding = true;
        byId('mailWriteTitle').textContent = 'Forward';
        reply.reset();
        field(reply,'reference').onchange?.();
        field(reply,'subject').value = ('Fwd: ' + byId('mailThreadTitle').textContent).slice(0,240);
        field(reply,'text').value = ['Forwarded submission ' + id,...record.answers.map(item => item.label + ': ' + item.value)].join('\n');
        field(reply,'format').value = 'text';
        composer.reset();
        recipients.reset();
        field(reply,'to').focus();
        status.textContent = 'Review the submitted answers and choose a recipient. Internal notes are excluded.';
    };
    byId('mailInsertReply').onclick = async () => {
        if (!templates.value) { status.textContent = 'Choose a saved email template.'; return; }
        const current = revision;
        try {
            const result = await request(url(),{action:'template',id:selected,template:templates.value});
            composer.sync();
            if (current !== revision || field(reply,'text').value && !confirm('Replace the subject and message with this template?')) return;
            dirty.add(reply);
            field(reply,'text').value = result.text;
            field(reply,'format').value = 'text';
            composer.display();
            field(reply,'subject').value = result.subject;
            field(reply,'confirmLive').checked = false;
            status.textContent = result.warnings.join(' ') || 'Review the rendered text before sending.';
        } catch (error) { status.textContent = error.message; }
    };

    async function save(changes) {
        if (!selected) return;
        try {
            const current = revision;
            await request(url(),{id:selected,action:'save',...changes});
            if (current !== revision) return;
            dirty.delete('draft' in changes ? reply : metadata);
            status.textContent = 'Conversation saved.';
            return true;
        } catch (error) {
            status.textContent = error.message;
        }
    }

    metadata.onsubmit = event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(metadata));
        void save({starred:'0',...data});
    };
    byId('mailSaveThreadDraft').onclick = () => {
        composer.sync();
        const draft = {draft:field(reply,'text').value,...recipients.values()};
        for (const key of ['subject','signature','format','reference']) draft[key] = field(reply,key).value;
        void save(draft);
    };
    byId('mailClearThreadDraft').onclick = async () => {
        const id = selected;
        if (confirm('Clear the saved draft and reset this message?') && await save({draft:''}) && id === selected) await open(id);
    };
    reply.onsubmit = async event => {
        event.preventDefault();
        if (!selected || dirty.has(metadata) && !confirm('Discard unsaved organization changes and send?')) return;
        if (!recipients.valid() || !composer.valid()) return;
        const {file,...data} = Object.fromEntries(new FormData(reply));
        Object.assign(data,recipients.values());
        const buttons = [...reply.querySelectorAll('button')];
        buttons.forEach(button => { button.disabled = true; });
        try {
            const id = selected;
            const endpoint = url();
            if (data.scheduled) data.scheduled = new Date(data.scheduled).toISOString();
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
            field(reply,'reference').onchange();
        }
    };
    return {
        accounts:inbox.accounts,
        refresh:() => inbox.load(true),
        visit(id,name) {
            if (reader.hidden || back()) inbox.visit(id,name);
        },
        init(path,settings) {
            folder = path;
            writable = settings.writable;
            byId('mailCompose').hidden = !writable || !reader.hidden;
            senderOptions(reply,settings);
            inbox.init(path,settings.writable);
        },
    };
}
