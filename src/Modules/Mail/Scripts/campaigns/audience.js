import { csvCell, downloadCopy } from '../../../../Shared/Scripts/download.js';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';

const states = ['pending','active','unsubscribed','bounced','complained','blocked'];

export function mountAudience() {
    const panel = byId('mailAudience');
    const search = byId('audienceSearch');
    const importer = byId('audienceImport');
    const output = byId('audienceStatus');
    const rows = byId('audienceRows');
    let folder = '', page = 1, revision = 0;
    let reading, saving = false;
    function url(extra) {
        // Only filters belong in the URL. request() sends the live CSRF token on writes.
        const filters = new FormData(search);
        return routeUrl('formInbox', {view:'audience', folder, page, q:filters.get('q'),
            list:filters.get('list'), status:filters.get('status'), ...extra});
    }

    function display(item,writable) {
        const li = document.createElement('li');
        const details = document.createElement('details');
        const summary = document.createElement('summary');
        summary.textContent = item.email + ' · ' + item.list + ' · ' + item.status;
        const history = document.createElement('ol');
        for (const change of item.consent) {
            const line = document.createElement('li');
            line.textContent = new Date(change.at * 1000).toLocaleString() + ' · ' + change.event + ' · ' + change.source
                + (change.wording ? ' · ' + change.wording : '');
            history.append(line);
        }
        details.append(summary,history);
        if (writable) {
            const form = document.createElement('form');
            form.method = 'post';
            form.className = 'compactToolbar';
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
            form.append(status,tags,save);
            form.onsubmit = event => {
                event.preventDefault();
                void load({action:'update',id:item.id,status:status.value,tags:tags.value});
            };
            details.append(form);
        }
        li.append(details);
        return li;
    }

    async function load(data) {
        if (saving) return;
        const current = ++revision;
        reading?.abort();
        reading = data ? null : new AbortController();
        saving = !!data;
        if (saving) search.inert = importer.inert = rows.inert = true;
        try {
            if (data?.action === 'import') {
                data.csv = await data.csv.text();
                if (current !== revision) return;
            }
            const result = await request(url(), data, {signal:reading?.signal});
            if (current !== revision) return;
            page = result.page;
            output.textContent = (result.notice ? result.notice + ' ' : '') + result.total + ' subscribers';
            rows.replaceChildren(...result.records.map(item => display(item,result.writable)));
            importer.hidden = !result.writable;
            byId('audiencePrev').disabled = page <= 1;
            byId('audienceNext').disabled = page * 25 >= result.total;
        } catch (error) {
            if (current === revision) output.textContent = error.message;
        } finally {
            if (data) saving = search.inert = importer.inert = rows.inert = false;
        }
    }

    search.onsubmit = event => { event.preventDefault(); page = 1; void load(); };
    importer.onsubmit = event => {
        event.preventDefault();
        const {list,csv} = Object.fromEntries(new FormData(importer));
        if (csv.size > 130000) { output.textContent = 'Choose a CSV below 130 KB.'; return; }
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
    panel.ontoggle = () => { if (panel.open) void load(); };
    return path => {
        if (folder !== path) {
            ++revision;
            rows.replaceChildren();
            search.reset();
            importer.reset();
            page = 1;
        }
        folder = path;
        if (panel.open) void load();
    };
}
