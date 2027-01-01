import { listTable, tableLink } from '../../../../Shared/Scripts/listTable.js';
import { iconButton } from '../../../../Shared/Scripts/iconButton.js';
import { createElement, Inbox, Mail, Star, FilePen, Archive, CircleAlert, MailOpen, Trash2, Undo2 } from 'lucide';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';
import { decide } from '../../../../Shared/Scripts/panels.js';

function node(tag,text) {
    const el = document.createElement(tag);
    el.textContent = text;
    return el;
}

export function mountInbox(open,showEmail) {
    const search = byId('mailThreadSearch');
    const source = byId('mailSource');
    const filter = byId('mailboxFilter');
    const folder = search.elements.namedItem('mailFolder');
    const query = search.elements.namedItem('q');
    const folders = byId('mailFolders');
    const icons = {inbox:Inbox,unread:Mail,starred:Star,drafts:FilePen,archive:Archive,spam:CircleAlert,trash:Trash2};
    for (const option of folder.options) {
        const button = node('button','');
        button.type = 'button';
        button.value = option.value;
        button.append(createElement(icons[option.value],{'aria-hidden':'true'}),option.text);
        folders.append(button);
    }
    function syncFolders() {
        folders.hidden = !!source.value;
        folder.hidden = !!source.value || !!folders.offsetWidth;
        for (const button of folders.children) button.setAttribute('aria-pressed',String(button.value === folder.value));
    }
    new ResizeObserver(syncFolders).observe(folders);
    const status = byId('mailThreadStatus');
    const list = byId('mailThreadList');
    const empty = byId('mailEmpty');
    byId('mailConnect').onclick = () => document.querySelector('[data-mail-view=mailboxes]').click();
    const bulk = byId('mailMoveThreads');
    const all = byId('mailSelectPage');
    const next = byId('mailThreadNext');
    const previous = byId('mailThreadPrevious');
    const selected = () => [...list.querySelectorAll('input:checked')].map(input => input.value);
    const endpoint = (view,params) => routeUrl('formInbox',{folder:path,view,...params});
    let activeSource = '', path, writable, accounts = {}, snapshot, remoteFolder = 'INBOX', page = 1, revision = 0, timer;

    const grid = listTable({id:'inbox',label:'Conversations',table:byId('mailTable'),tools:search,flex:2,
        columns:[[all,null,40],['From','sender',180,100],['Subject','subject',195,120],['Status','status',110,90],
            ['Received','received',108],['Actions',null,100]],
        sort:'received',direction:'desc',onSort:() => { page = 1; void load(); }});

    function selection() {
        const count = selected().length;
        bulk.hidden = !count;
        byId('mailSelected').textContent = count + ' selected';
        all.checked = count > 0 && count === list.childElementCount;
        all.indeterminate = count > 0 && !all.checked;
    }

    function row(item,email) {
        const tr = document.createElement('tr');
        const cell = value => {
            const td = tr.insertCell();
            td.append(value);
            return td;
        };
        const unread = email ? item.unread : !item.read;
        tr.toggleAttribute('data-unread',unread);
        if (!email && writable) {
            const check = document.createElement('input');
            check.type = 'checkbox';
            check.value = item.id;
            check.setAttribute('aria-label','Select ' + item.subject);
            check.onchange = selection;
            cell(check);
        } else cell('');
        const sender = item.sender || item.from || 'Unknown sender';
        const from = cell(sender);
        if (item.address && sender !== item.address) from.append(node('small',item.address));
        const subject = tableLink((item.starred ? '★ ' : '') + (item.subject || 'No subject'),
            () => email ? remoteAction(item,'open') : open(item.id));
        const message = cell(subject);
        if (item.preview) message.append(node('small',item.preview));
        cell(node('small',email ? item.label || (unread ? 'Unread' : 'Read') :
            [item.status[0].toUpperCase() + item.status.slice(1),item.priority === 'high' ? 'High' : ''].filter(Boolean).join(' · ')));
        const date = new Date(item.received || item.date);
        const time = cell(isNaN(date) ? '—' : date.toLocaleDateString(undefined,{month:'short',day:'numeric'}));
        time.title = isNaN(date) ? '' : date.toLocaleString();
        const actions = cell('');
        if (writable) {
            const mark = unread ? 'read' : 'unread';
            actions.append(iconButton('Mark as ' + mark,unread ? MailOpen : Mail,() =>
                email ? remoteAction(item,mark) : change([item.id],mark)));
            const restore = item.folder === 'trash';
            actions.append(iconButton(restore ? 'Restore to inbox' : 'Delete',restore ? Undo2 : Trash2,event =>
                email ? remoteAction(item,'trash',event.currentTarget) : change([item.id],restore ? 'inbox' : 'trash')));
        }
        return tr;
    }

    function display(items,more = false) {
        const email = !!source.value;
        grid.render(items.map(item => row(item,email)));
        all.hidden = email || !writable;
        all.disabled = !items.length;
        selection();
        previous.parentElement.hidden = page === 1 && !more;
        previous.disabled = page === 1;
        next.disabled = !more;
        byId('mailPageNumber').textContent = 'Page ' + page;
        empty.hidden = items.length > 0;
        const filtered = !!query.value.trim() || email && filter.value !== 'all';
        empty.querySelector('h3').textContent = filtered ? 'No matches' : email && !snapshot ? 'Refresh to load email' :
            email ? 'No recent messages' : folder.selectedOptions[0].text + ' is empty';
        empty.querySelector('p').textContent = filtered ? 'Try another search or clear your filters.' :
            email ? 'Refresh retrieves the latest 10 headers from the past 30 days.' :
            folder.value === 'inbox' ? 'Messages from forms on this site will appear here.' : 'Choose another folder to see more conversations.';
        byId('mailResetSearch').hidden = !filtered;
        byId('mailConnect').hidden = !writable || filtered || email || folder.value !== 'inbox';
        byId('mailScope').parentElement.hidden = !email;
        byId('mailScope').textContent = email ? remoteFolder + ' · Latest 10 in 30 days' +
            (snapshot ? ' · Updated ' + new Date(snapshot.at * 1000).toLocaleString() : '') :
            '';
    }

    function filterEmail() {
        const term = query.value.trim().toLowerCase();
        const {sort,direction} = grid.order;
        const value = item => ({
            sender:item.from, subject:item.subject, status:item.label || (item.unread ? 'Unread' : 'Read'),
            received:Date.parse(item.date) || 0,
        })[sort];
        const compare = new Intl.Collator(undefined,{numeric:true,sensitivity:'base'}).compare;
        display((snapshot?.items || []).filter(item =>
            (filter.value === 'all' || item[filter.value]) &&
            [item.from,item.subject,item.submission,item.label].some(value => value?.toLowerCase().includes(term)))
            .sort((a,b) => compare(value(a),value(b)) * (direction === 'desc' ? -1 : 1)));
    }

    async function perform(task,lockHeader = true) {
        const current = ++revision;
        status.textContent = '';
        byId('mailTable').tHead.inert = lockHeader;
        all.disabled = true;
        list.inert = bulk.inert = next.parentElement.inert = true;
        byId('mailInbox').setAttribute('aria-busy','true');
        try {
            const render = await task();
            if (current === revision) render();
        } catch (error) {
            if (current === revision) {
                if (!source.value) display([]);
                status.textContent = error.message + ' Refresh to retry.';
            }
        } finally {
            if (current === revision) {
                byId('mailTable').tHead.inert = false;
                all.disabled = !list.childElementCount;
                list.inert = bulk.inert = next.parentElement.inert = false;
                byId('mailInbox').removeAttribute('aria-busy');
            }
        }
    }

    function remoteAction(item,action,trigger) {
        const account = accounts[source.value];
        const original = snapshot;
        const scope = {mailbox:source.value,mailFolder:remoteFolder,revision:account.revision,validity:snapshot?.validity};
        return perform(async () => {
            if (action === 'trash' && !await decide('Move “' + item.subject + '” to Trash on ' + account.name + '?','Move to Trash',trigger)) return () => {};
            if (accounts[source.value] !== account || snapshot !== original || remoteFolder !== scope.mailFolder) return () => {};
            status.textContent = 'Contacting mailbox…';
            const result = await request(endpoint('mailboxes'),{...scope,action,uid:item?.uid ?? '',confirm:action === 'trash' ? '1' : ''});
            return () => {
                status.textContent = '';
                if (action === 'refresh') {
                    snapshot = result;
                    if (remoteFolder === 'INBOX') account.snapshot = snapshot;
                } else if (action === 'trash') {
                    snapshot.items = snapshot.items.filter(entry => entry !== item);
                    status.textContent = result.notice;
                } else {
                    item.unread = result.message.unread;
                    if (action === 'open') showEmail(result.message);
                }
                filterEmail();
            };
        });
    }

    function load(refresh = false) {
        clearTimeout(timer);
        if (source.value) return refresh ? remoteAction(null,'refresh') : filterEmail();
        return perform(async () => {
            const result = await request(endpoint('threads',{mailFolder:folder.value,q:query.value.trim(),page,...grid.order}));
            return () => {
                if (page > 1 && !result.items.length) { page--; void load(); return; }
                display(result.items,result.more);
            };
        },false);
    }

    async function change(ids,action) {
        if (!ids.length || !writable) return;
        const marking = ['read','unread'].includes(action);
        await perform(async () => {
            const result = await request(endpoint('threads'),{action:marking ? action : 'move',ids:ids.join(','),destination:action});
            return () => {
                void load();
                status.textContent = action === 'trash' ? 'Moved to Trash. Restore from the Trash folder.' : result.notice;
            };
        });
    }

    function switchSource(name = 'INBOX',refresh = false) {
        ++revision;
        activeSource = source.value;
        byId('mailTable').tHead.inert = false;
        list.inert = bulk.inert = next.parentElement.inert = false;
        byId('mailInbox').removeAttribute('aria-busy');
        remoteFolder = name;
        snapshot = name === 'INBOX' ? accounts[source.value]?.snapshot : null;
        filter.hidden = !source.value;
        syncFolders();
        query.placeholder = source.value ? 'Search sender, subject or label' : 'Search sender, subject or message';
        filter.value = 'all';
        query.value = '';
        page = 1;
        status.textContent = '';
        display([]);
        void load(refresh);
    }
    all.onchange = () => {
        for (const check of list.querySelectorAll('input')) check.checked = all.checked;
        selection();
    };
    bulk.onsubmit = event => {
        event.preventDefault();
        const action = event.submitter.value;
        void change(selected(),action === 'move' ? bulk.elements.namedItem('destination').value : action);
    };
    source.onchange = () => {
        if (source.value === '+') {
            source.value = activeSource;
            document.querySelector('[data-mail-view=mailboxes]').click();
        } else switchSource();
    };
    filter.onchange = filterEmail;
    folder.onchange = () => { syncFolders(); page = 1; void load(); };
    search.onsubmit = event => { event.preventDefault(); page = 1; void load(); };
    query.oninput = () => {
        clearTimeout(timer);
        page = 1;
        timer = setTimeout(() => load(),250);
    };
    byId('mailResetSearch').onclick = () => { query.value = ''; filter.value = 'all'; page = 1; void load(); query.focus(); };
    previous.onclick = () => { page--; void load(); };
    next.onclick = () => { page++; void load(); };
    return {
        load,
        init(site,canEdit) {
            path = site;
            writable = canEdit;
            source.hidden = !writable;
            void load();
        },
        accounts(available) {
            const current = source.value;
            accounts = available;
            source.replaceChildren(new Option('Site forms',''),...Object.entries(accounts).map(([id,account]) => new Option(account.name,id)));
            source.append(new Option('Connect mailbox…','+'));
            if (current) {
                source.value = Object.hasOwn(accounts,current) ? current : '';
                switchSource();
            }
        },
        visit(id,name) {
            document.querySelector('[data-mail-view=conversations]').click();
            source.value = id;
            switchSource(name,true);
        },
    };
}
