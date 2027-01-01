import { Mail } from 'lucide';
import { emptyList, listEditor } from '../listEditor.js';
import { localTable, tableRow, tableLink } from '../../../../Shared/Scripts/listTable.js';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';
import { confirmRemoval } from '../../../../Shared/Scripts/panels.js';

export function mountMailboxes(inbox) {
    const panel = byId('mailboxesPanel');
    const form = byId('mailboxConnection');
    const refresh = byId('mailboxRefresh');
    const select = refresh.elements.namedItem('mailbox');
    const mailFolder = refresh.elements.namedItem('mailFolder');
    const manage = byId('mailboxFolders');
    const status = byId('mailboxStatus');
    const folders = byId('imapFolders');
    let folder = '', accounts = {}, revision = 0, loaded = false;
    form.inert = refresh.inert = true;
    const url = () => routeUrl('formInbox',{view:'mailboxes',folder});
    const params = () => ({mailbox:select.value,mailFolder:mailFolder.value,revision:accounts[select.value]?.revision});

    const list = byId('mailboxList');
    const empty = emptyList(Mail,'No connected mailboxes','Read recent email in Conversations with an IMAP account. Replies use a separate sending connection.');
    const editor = listEditor(list,byId('mailboxEditor'),byId('mailboxNew'),empty,() => {
        select.value = '';
        choose();
    });
    const display = localTable({host:list,label:'Mailboxes',filter:['sync','sync modes'],
        columns:[['Name','name',170,110],['Reference','id',145,110],['IMAP host','host',220,110],['Sync','sync',120,85]],
        empty,render:item => tableRow(
            tableLink(item.name,() => edit(item.id)),item.id,item.host,item.sync)});
    function edit(id) {
        select.value = id;
        choose();
        editor.open();
        form.elements.namedItem('name').focus();
    }

    function resetMessages() {
        ++revision;
        status.textContent = '';
    }

    async function run(data,notice,done) {
        const current = ++revision;
        status.textContent = notice;
        panel.setAttribute('aria-busy','true');
        const writing = ['save','remove','create','rename'].includes(data?.action);
        if (writing) byId('mailboxEditor').inert = byId('mailboxListBack').disabled = byId('mailboxSave').disabled = true;
        try {
            const response = await request(url(),data);
            if (current !== revision) return;
            status.textContent = '';
            done(response);
        } catch (error) {
            if (current === revision) status.textContent = error.message;
        } finally {
            if (current === revision) panel.removeAttribute('aria-busy');
            if (writing) {
                byId('mailboxEditor').inert = byId('mailboxListBack').disabled = false;
                byId('mailboxSave').disabled = form.inert;
            }
        }
    }

    function choose() {
        resetMessages();
        panel.removeAttribute('aria-busy');
        folders.replaceChildren();
        manage.reset();
        mailFolder.value = 'INBOX';
        const saved = accounts[select.value];
        refresh.hidden = !saved;
        byId('mailboxName').textContent = saved?.name || '';
        manage.hidden = !saved;
        form.reset();
        if (!saved) return;
        form.elements.namedItem('reference').value = select.value;
        for (const key of ['name','host','port','keyword','label']) form.elements.namedItem(key).value = saved[key] ?? '';
        form.elements.namedItem('scheduled').checked = !!saved.scheduled;
    }

    function load(data) {
        return run(data,'Loading mailboxes…',({accounts:available,writable}) => {
            loaded = true;
            form.inert = refresh.inert = !writable;
            accounts = available;
            inbox.accounts(available);
            const current = data?.reference ?? select.value;
            editor.allow(writable);
            if (!writable || data?.action === 'remove') editor.close();
            if (!writable) list.hidden = true;
            display(Object.entries(accounts).map(([id,item]) => ({
                id,name:item.name,host:item.host,sync:item.scheduled ? 'Scheduled' : 'Manual',
            })));
            select.value = Object.hasOwn(accounts,current) ? current : '';
            byId('mailboxSave').disabled = !writable;
            choose();
            if (data) status.textContent = data.action === 'save' ? 'Mailbox saved.' : 'Mailbox removed.';
        });
    }

    form.onsubmit = event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(form));
        form.elements.namedItem('password').value = '';
        resetMessages();
        void load({action:'save',...data});
    };
    mailFolder.oninput = () => {
        resetMessages();
        panel.removeAttribute('aria-busy');
    };
    byId('mailboxListFolders').onclick = () => {
        if (!accounts[select.value]) return;
        void run({action:'folders',...params()},'Reading folders…',result => {
            folders.replaceChildren(...result.folders.map(name => new Option(name,name)));
            status.textContent = result.folders.length + ' folders available in the IMAP folder field.';
            mailFolder.focus();
        });
    };
    manage.onsubmit = event => {
        event.preventDefault();
        const action = event.submitter?.value;
        const newFolder = manage.elements.namedItem('newFolder').value.trim();
        if (!refresh.reportValidity() || !action) return;
        const change = action === 'create' ? 'Create ' + newFolder : 'Rename ' + mailFolder.value + ' to ' + newFolder;
        if (!confirm(change + ' on ' + accounts[select.value].name + '?')) return;
        void run({action,...params(),newFolder},'Updating folder…',result => {
            resetMessages();
            panel.removeAttribute('aria-busy');
            folders.replaceChildren();
            manage.reset();
            mailFolder.value = result.folder;
            status.textContent = 'Folder updated. Refresh to load messages.';
        });
    };
    refresh.onsubmit = event => {
        event.preventDefault();
        inbox.visit(select.value,mailFolder.value);
    };
    byId('mailboxRemove').onclick = async event => {
        const reference = select.value;
        if (reference && await confirmRemoval('Remove mailbox connection',event.currentTarget)) {
            void load({action:'remove',reference});
        }
    };
    let loading;
    return path => {
        if (folder !== path) {
            loaded = false;
            byId('mailboxSave').disabled = form.inert = refresh.inert = true;
            accounts = {};
            select.value = '';
            display([]);
            choose();
        }
        folder = path;
        if (!loaded) loading ??= load().finally(() => { loading = null; });
        return loading;
    };
}
