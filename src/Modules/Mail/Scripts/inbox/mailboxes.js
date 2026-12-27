import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';
import { confirmRemoval } from '../../../../Shared/Scripts/panels.js';

export function mountMailboxes() {
    const panel = byId('mailboxesPanel');
    const form = byId('mailboxConnection');
    const refresh = byId('mailboxRefresh');
    const select = refresh.elements.namedItem('mailbox');
    const mailFolder = refresh.elements.namedItem('mailFolder');
    const manage = byId('mailboxFolders');
    const status = byId('mailboxStatus');
    const rows = byId('mailboxMessages');
    const message = byId('mailboxMessage');
    const filter = byId('mailboxFilter');
    const folders = byId('imapFolders');
    let folder = '', accounts = {}, revision = 0, loaded = false;
    form.inert = refresh.inert = true;
    const url = () => routeUrl('formInbox',{view:'mailboxes',folder});
    const params = () => ({mailbox:select.value,mailFolder:mailFolder.value,revision:accounts[select.value]?.revision});

    function resetMessages() {
        ++revision;
        message.hidden = true;
        byId('mailboxRaw').textContent = '';
        byId('mailboxDownload').onclick = null;
        rows.replaceChildren();
        status.textContent = '';
    }

    filter.onchange = () => {
        for (const item of rows.children) item.hidden = filter.value !== 'all' && !item.hasAttribute('data-' + filter.value);
    };

    async function run(data,notice,done) {
        const current = ++revision;
        status.textContent = notice;
        panel.setAttribute('aria-busy','true');
        try {
            const response = await request(url(),data);
            if (current !== revision) return;
            status.textContent = '';
            done(response);
        } catch (error) {
            if (current === revision) status.textContent = error.message + (rows.childElementCount ? ' Displayed messages may be stale. Refresh to retry.' : '');
        } finally {
            if (current === revision) panel.removeAttribute('aria-busy');
        }
    }

    function showMessage(item) {
        const bytes = Uint8Array.from(atob(item.eml),value => value.charCodeAt(0));
        byId('mailboxMessageSubject').textContent = item.subject || 'No subject';
        byId('mailboxMessageFrom').textContent = item.from;
        byId('mailboxRaw').textContent = new TextDecoder().decode(bytes);
        byId('mailboxDownload').onclick = () => {
            const link = document.createElement('a');
            link.download = 'mailbox-message.eml';
            link.href = URL.createObjectURL(new Blob([bytes],{type:'message/rfc822'}));
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href),30000);
        };
        message.hidden = false;
    }

    function render(snapshot,cached = false) {
        const scope = {...params(),validity:snapshot.validity};
        rows.replaceChildren();
        for (const item of snapshot.items) {
            const li = document.createElement('li');
            const button = document.createElement('button');
            const mark = document.createElement('button');
            button.type = mark.type = 'button';
            const subject = item.subject || 'No subject';
            button.textContent = [item.unread ? 'Unread' : '',subject,item.from,item.label,item.submission].filter(Boolean).join(' · ');
            li.toggleAttribute('data-label',!!item.label);
            li.toggleAttribute('data-unread',item.unread);
            mark.textContent = item.unread ? 'Mark read' : 'Mark unread';
            mark.setAttribute('aria-label',mark.textContent + ' · ' + subject);
            const change = action => {
                message.hidden = true;
                void run({...scope,action,uid:item.uid},'Updating mailbox…',result => {
                    if (action === 'open') showMessage(result.message);
                    item.unread = result.message.unread;
                    render(snapshot);
                });
            };
            button.onclick = () => change('open');
            mark.onclick = () => change(item.unread ? 'read' : 'unread');
            li.append(button,mark);
            rows.append(li);
        }
        filter.onchange();
        status.textContent = (cached ? 'Cached INBOX from ' : 'Last refresh ') + new Date(snapshot.at * 1000).toLocaleString()
            + (snapshot.items.length ? '' : ' · No recent messages.');
    }

    function choose() {
        resetMessages();
        panel.removeAttribute('aria-busy');
        folders.replaceChildren();
        manage.reset();
        mailFolder.value = 'INBOX';
        const saved = accounts[select.value];
        manage.hidden = !saved || refresh.hidden;
        form.reset();
        if (!saved) return;
        form.elements.namedItem('reference').value = select.value;
        for (const key of ['name','host','port','keyword','label']) form.elements.namedItem(key).value = saved[key] ?? '';
        form.elements.namedItem('scheduled').checked = !!saved.scheduled;
        if (saved.snapshot && !refresh.hidden) render(saved.snapshot,true);
    }

    function load(data) {
        return run(data,'Loading mailboxes…',({accounts:available,writable}) => {
            loaded = true;
            form.inert = refresh.inert = false;
            accounts = available;
            const current = data?.reference ?? select.value;
            const options = Object.entries(accounts).map(([id,item]) => new Option(item.name,id));
            select.replaceChildren(new Option('Choose mailbox',''),...options);
            select.value = Object.hasOwn(accounts,current) ? current : '';
            form.hidden = refresh.hidden = !writable;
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
    select.onchange = choose;
    mailFolder.oninput = () => {
        resetMessages();
        panel.removeAttribute('aria-busy');
    };
    byId('mailboxListFolders').onclick = () => {
        if (!select.reportValidity()) return;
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
        message.hidden = true;
        void run({action:'refresh',...params()},'Loading mailbox…',snapshot => {
            if (mailFolder.value.toUpperCase() === 'INBOX') accounts[select.value].snapshot = snapshot;
            render(snapshot);
        });
    };
    byId('mailboxRemove').onclick = async event => {
        const reference = select.value;
        if (reference && await confirmRemoval('Remove mailbox connection',event.currentTarget)) {
            void load({action:'remove',reference});
        }
    };
    panel.ontoggle = () => { if (panel.open && !loaded) void load(); };
    return path => {
        if (folder !== path) {
            loaded = false;
            form.inert = refresh.inert = true;
            accounts = {};
            select.replaceChildren();
            choose();
        }
        folder = path;
        if (panel.open && !loaded) void load();
    };
}
