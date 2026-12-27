import { byId, csrf, request } from '../Shared/js/api.js';
import { routeUrl } from '../Shared/js/routes.js';
import { confirmRemoval, showPanel } from '../Shared/js/panels.js';

export function mountFormInbox() {
    const trigger = byId('builderInbox');
    const panel = byId('builderFormInbox');
    const folder = byId('inboxFolder');
    const list = byId('inboxEntries');
    const signups = byId('inboxSignups');
    const status = byId('inboxStatus');
    const prev = byId('inboxPrev');
    const next = byId('inboxNext');
    const filter = byId('inboxFilter');
    const storage = byId('inboxStorage');
    const enableSqlite = byId('inboxEnableSqlite');
    const restore = byId('inboxRestore');
    const controls = panel.querySelector('form');
    let current = 1;
    let busy = false;

    function element(tag,text) {
        const node = document.createElement(tag);
        node.textContent = text;
        return node;
    }
    function row(item,writable) {
        const entry = document.createElement('details');
        const summary = element('summary',item.form);
        if (!item.read) summary.prepend(element('strong','New'));
        const time = new Date(item.received).toLocaleString();
        summary.append(element('small',item.page + ' · ' + time));
        entry.append(summary);
        const answers = document.createElement('dl');
        for (const answer of item.answers) answers.append(element('dt',answer.label),element('dd',answer.value));
        const delivery = element('a','Delivery history');
        delivery.href = routeUrl('mail',{folder:folder.value.trim(),submission:item.id.replace(/-read$/,'')});
        delivery.target = '_blank';
        delivery.rel = 'noopener';
        entry.append(answers,delivery);
        if (writable) {
            const read = element('button',item.read ? 'Mark unread' : 'Mark read');
            read.onclick = () => load(current,{id:item.id,action:item.read ? 'unread' : 'read'});
            const remove = element('button','Delete');
            remove.className = 'danger';
            remove.onclick = async () => {
                if (await confirmRemoval('Delete submission',remove) && entry.isConnected) {
                    await load(current,{id:item.id,action:'delete'});
                }
            };
            entry.append(read,remove);
        }
        return entry;
    }
    async function load(page,data,upload) {
        if (busy) return;
        busy = true;
        controls.inert = list.inert = true;
        signups.disabled = prev.disabled = next.disabled = true;
        status.textContent = 'Loading submissions…';
        try {
            const path = folder.value.trim();
            const url = routeUrl('formInbox',{folder:path,filter:filter.value,page});
            let result;
            if (upload) {
                const body = new FormData();
                body.append('action','restore');
                body.append('backup',upload);
                result = await request(url,undefined,{method:'POST',headers:{'X-CSRF-Token':csrf},body});
            } else {
                result = await request(url,data);
            }
            byId('inboxBackend').textContent = result.storage === 'sqlite' ? 'SQLite storage' : 'Private file storage';
            byId('inboxBackup').href = routeUrl('formInbox',{folder:path,list:'backup'});
            byId('inboxMail').href = routeUrl('mail',{folder:path});
            enableSqlite.hidden = !result.canEnableSqlite;
            byId('inboxRestoreLabel').hidden = !result.writable;
            storage.hidden = false;
            list.replaceChildren(...result.items.map(item => row(item,result.writable)));
            current = result.page;
            signups.disabled = false;
            status.textContent = result.total ? result.total + (result.total === 1 ? ' submission' : ' submissions') + ' · Page ' + current + ' of ' + result.pages
                : filter.value === 'unread' ? 'No unread submissions.' : 'No submissions yet. Send a test from the deployed site.';
            if (result.notice) status.textContent = result.notice + ' ' + status.textContent;
            prev.disabled = current <= 1;
            next.disabled = current >= result.pages;
        } catch (error) {
            storage.hidden = true;
            status.textContent = error.message;
            list.replaceChildren();
        } finally {
            busy = controls.inert = list.inert = false;
        }
    }
    signups.onclick = async () => {
        const path = folder.value.trim();
        signups.disabled = true;
        try {
            const {emails} = await request(routeUrl('formInbox',{folder:path,list:'signups'}));
            if (path !== folder.value.trim() || panel.inert) return;
            if (!emails.length) {
                status.textContent = 'No newsletter signups in this folder.';
                return;
            }
            // Quote CSV fields and protect spreadsheet users from formula prefixes.
            const rows = emails.map(value => '"' + value.replace(/^[=+@-]/,"'$&").replaceAll('"','""') + '"');
            const csv = new Blob(['Email\r\n' + rows.join('\r\n') + '\r\n'],{type:'text/csv;charset=utf-8'});
            const link = document.createElement('a');
            link.href = URL.createObjectURL(csv);
            link.download = 'newsletter-emails.csv';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href),30000);
        } catch (error) {
            status.textContent = error.message;
        } finally {
            if (path === folder.value.trim()) signups.disabled = false;
        }
    };
    controls.onsubmit = event => { event.preventDefault(); load(1); };
    enableSqlite.onclick = () => load(current,{action:'enableSqlite'});
    restore.onchange = () => {
        if (restore.files[0]) void load(1,undefined,restore.files[0]);
        restore.value = '';
    };
    folder.oninput = () => {
        storage.hidden = true;
        list.replaceChildren();
        signups.disabled = prev.disabled = next.disabled = true;
        status.textContent = 'Choose Open to load this folder.';
    };
    filter.onchange = () => load(1);
    prev.onclick = () => load(current - 1);
    next.onclick = () => load(current + 1);
    trigger.onclick = () => {
        showPanel(panel,trigger);
        load(1).then(() => { if (!panel.inert) folder.focus(); });
    };
    panel.addEventListener('closing',() => list.replaceChildren());
}
