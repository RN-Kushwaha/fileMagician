import { Users } from 'lucide';
import { emptyList, statusBadge } from '../listEditor.js';
import { listTable, tableRow, tableLink } from '../../../../Shared/Scripts/listTable.js';
import { dateTimeLabel } from '../../../../Shared/Scripts/datetime.js';
import { csvCell, downloadCopy } from '../../../../Shared/Scripts/download.js';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';

const states = ['pending','active','unsubscribed','bounced','complained','blocked'];

export function mountAudience() {
    const search = byId('audienceSearch');
    const importer = byId('audienceImport');
    const output = byId('audienceStatus');
    const rows = byId('audienceRows');
    let folder = '', page = 1, revision = 0;
    let reading, saving = false;
    const dialog = byId('audienceDialog');
    const details = byId('audienceDetails');
    const errorMessage = byId('audienceError');
    const add = byId('audienceAdd');
    const grid = listTable({id:'subscribers',label:'Subscribers',tools:search,table:byId('audienceTable'),
        columns:[['Email','email',210,140],['List','list',130,80],['Status','status',130,92],
            ['Tags','tags',140,80],['Updated','updated',185,110]],
        sort:'updated',direction:'desc',onSort:restart});
    const empty = emptyList(Users,'No subscribers yet','Collect signups from your site or import a CSV of pending subscribers.');
    const upload = document.createElement('button');
    upload.className = 'primary';
    upload.textContent = 'Import subscribers';
    upload.onclick = () => add.click();
    empty.append(upload);
    empty.hidden = true;
    grid.scroll.after(empty);
    let timer;
    function restart() {
        clearTimeout(timer);
        page = 1;
        void load();
    }
    function show(title,importing) {
        errorMessage.textContent = '';
        byId('audienceTitle').textContent = title;
        details.replaceChildren();
        importer.hidden = !importing;
        dialog.showModal();
    }
    dialog.querySelector('header button').onclick = () => dialog.close();
    dialog.oncancel = event => { if (saving) event.preventDefault(); };
    add.onclick = () => show('Import subscribers',true);

    function url(extra) {
        // Only filters belong in the URL. request() sends the live CSRF token on writes.
        const filters = new FormData(search);
        return routeUrl('formInbox', {view:'audience', folder, page, ...grid.order, q:filters.get('q'),
            list:filters.get('list'), status:filters.get('status'), ...extra});
    }

    function display(item,writable) {
        const email = tableLink(item.email,() => view(item,writable));
        email.title = writable ? 'Edit subscriber and view consent history' : 'View consent history';
        return tableRow(email,item.list,statusBadge(item.status),item.tags.join(', ') || '—',dateTimeLabel(document.createElement('time'),item.updated));
    }

    function view(item,writable) {
        show(item.email + ' · ' + item.list,false);
        const heading = document.createElement('h3');
        heading.textContent = 'Consent history';
        const history = document.createElement('ol');
        for (const change of item.consent) {
            const line = document.createElement('li');
            line.textContent = new Date(change.at * 1000).toLocaleString() + ' · ' + change.event + ' · ' + change.source
                + (change.wording ? ' · ' + change.wording : '');
            history.append(line);
        }
        details.append(heading,history);
        if (writable) {
            const form = document.createElement('form');
            form.method = 'post';
            form.className = 'mailFields';
            const tags = document.createElement('input');
            tags.setAttribute('aria-label','Subscriber tags');
            tags.placeholder = 'Comma-separated tags';
            tags.value = item.tags.join(', ');
            tags.maxLength = 800;
            const status = document.createElement('select');
            status.setAttribute('aria-label','Subscriber status');
            status.replaceChildren(...states.filter(state => state === item.status || !['pending','active'].includes(state))
                .map(state => new Option(state,state)));
            status.value = item.status;
            const save = document.createElement('button');
            save.textContent = 'Save subscriber';
            const stateLabel = document.createElement('label');
            stateLabel.append('Status',status);
            const tagLabel = document.createElement('label');
            tagLabel.append('Tags',tags);
            save.className = 'primary';
            form.append(stateLabel,tagLabel,save);
            form.onsubmit = event => {
                event.preventDefault();
                void load({action:'update',id:item.id,status:status.value,tags:tags.value});
            };
            details.prepend(form);
        }
    }

    async function load(data) {
        if (saving) return;
        clearTimeout(timer);
        const current = ++revision;
        reading?.abort();
        reading = data ? null : new AbortController();
        saving = !!data;
        if (saving) search.inert = dialog.inert = grid.scroll.inert = true;
        rows.inert = true;
        byId('audiencePrev').parentElement.inert = true;
        output.textContent = saving ? 'Saving…' : 'Loading subscribers…';
        try {
            if (data?.action === 'import') {
                data.csv = await data.csv.text();
                if (current !== revision) return;
            }
            const result = await request(url(), data, {signal:reading?.signal});
            if (current !== revision) return;
            page = result.page;
            if (data) dialog.close();
            if (data?.action === 'import') importer.reset();
            const start = (page - 1) * 25;
            const range = result.total > 25 ? (start + 1) + '–' + (start + result.records.length) + ' of ' : '';
            output.textContent = (result.notice ? result.notice + ' ' : '') + range + result.total + (result.total === 1 ? ' subscriber' : ' subscribers');
            const filtered = [...new FormData(search).values()].some(value => value.trim());
            grid.render(result.records.map(item => display(item,result.writable)),filtered
                ? 'No matching subscribers. Try clearing the filters.'
                : '');
            empty.hidden = filtered || result.total > 0;
            upload.hidden = !result.writable;
            add.hidden = !result.writable;
            byId('audiencePrev').parentElement.hidden = page <= 1 && result.total <= 25;
            byId('audiencePrev').disabled = page <= 1;
            byId('audienceNext').disabled = page * 25 >= result.total;
        } catch (error) {
            if (current !== revision) return;
            output.textContent = error.message;
            if (dialog.open) errorMessage.textContent = error.message;
            if (!data) { empty.hidden = true; grid.render([],'Search again to retry.'); }
        } finally {
            if (current === revision) rows.inert = byId('audiencePrev').parentElement.inert = false;
            if (data) saving = search.inert = dialog.inert = grid.scroll.inert = false;
        }
    }

    search.onsubmit = event => { event.preventDefault(); restart(); };
    search.oninput = event => {
        if (event.target.tagName !== 'INPUT') return;
        clearTimeout(timer);
        timer = setTimeout(restart,300);
    };
    search.elements.status.onchange = restart;
    search.onreset = () => {
        clearTimeout(timer);
        timer = setTimeout(restart,0);
    };
    importer.onsubmit = event => {
        event.preventDefault();
        const {list,csv} = Object.fromEntries(new FormData(importer));
        if (csv.size > 130000) { errorMessage.textContent = 'Choose a CSV below 130 KB.'; return; }
        void load({action:'import',list,csv});
    };
    byId('audiencePrev').onclick = () => { if (saving) return; --page; void load(); };
    byId('audienceNext').onclick = () => { if (saving) return; ++page; void load(); };
    byId('audienceExport').onclick = async event => {
        const button = event.currentTarget;
        const current = revision;
        button.disabled = true;
        try {
            const {records} = await request(url({export:1}));
            if (current !== revision) return;
            const keys = ['email','list','status','tags','consent'];
            const csv = [keys.join(','),...records.map(record => keys.map(key => csvCell(record[key])).join(','))].join('\r\n');
            downloadCopy('subscribers.csv', new Blob([csv], {type:'text/csv;charset=utf-8'}));
        } catch (error) {
            if (current === revision) output.textContent = error.message;
        } finally {
            button.disabled = false;
        }
    };
    return path => {
        if (folder !== path) {
            ++revision;
            rows.replaceChildren();
            add.hidden = true;
            dialog.close();
            search.reset();
            importer.reset();
            page = 1;
        }
        folder = path;
        void load();
    };
}
