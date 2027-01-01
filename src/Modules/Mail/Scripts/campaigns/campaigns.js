import { Send } from 'lucide';
import { emptyList, listEditor, statusBadge } from '../listEditor.js';
import { dateTimeLabel } from '../../../../Shared/Scripts/datetime.js';
import { localTable, tableRow } from '../../../../Shared/Scripts/listTable.js';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';

export function mountCampaigns() {
    const form = byId('campaignForm');
    const field = key => form.elements.namedItem(key);
    const status = byId('campaignStatus');
    const review = byId('campaignReview');
    const previewButton = byId('campaignPreview');
    function options(key,label,entries,target) {
        const select = field(key);
        const current = select.value;
        select.replaceChildren(new Option(label,''),...entries.map(([id,name]) => new Option(name,id)));
        if (entries.some(([id]) => id === current)) select.value = current;
        const setup = byId(target);
        setup.hidden = !!entries.length;
        select.disabled = !entries.length;
        previewButton.disabled = field('template').disabled || field('reference').disabled;
    }
    byId('campaignTemplates').onclick = () => document.querySelector('[data-mail-view=templates]').click();
    byId('campaignConnections').onclick = () => document.querySelector('[data-mail-view=connections]').click();
    let folder, revision, serial = 0;
    const url = () => routeUrl('formInbox',{view:'campaigns',folder});
    const reset = () => {
        ++serial;
        field('confirm').checked = false;
        review.disabled = review.hidden = true;
        revision = '';
    };

    const host = byId('campaignRows');
    const empty = emptyList(Send,'No campaigns yet','Choose a newsletter template and an audience, then review recipients before scheduling.');
    const editor = listEditor(host,byId('campaignEditor'),byId('campaignNew'),empty,() => {
        reset();
        form.reset();
        status.textContent = '';
    });
    const display = localTable({host,label:'Campaigns',filter:['state','statuses'],
        columns:[['Subject','subject',170,110],['List','list',95,70],['Mode','mode',90],['Status','state',105,90],
            ['Start','start',185,100],['Recipients','count',110],['Pending','pending',96],['Actions',null,155]],
        render:row,empty});

    function row(item) {
        const actions = document.createElement('div');
        actions.className = 'toolbar';
        if (['scheduled','paused','preparing'].includes(item.state)) {
            const control = (label,state) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = label;
                button.onclick = () => {
                    if (state === 'cancelled' && !confirm('Cancel all remaining messages for this campaign?')) return;
                    void update({action:'change',id:item.id,state});
                };
                actions.append(button);
            };
            if (item.state === 'scheduled') control('Pause','paused');
            if (item.state === 'paused') control('Resume','scheduled');
            control('Cancel','cancelled');
        }
        return tableRow(item.subject,item.list,item.mode,statusBadge(item.state),dateTimeLabel(document.createElement('time'),item.start),
            item.count,item.pending,actions);
    }

    async function update(data) {
        const path = folder;
        reset();
        if (!data) status.textContent = 'Loading campaigns…';
        try {
            const notice = data ? (await request(url(),data)).notice : '';
            if (path !== folder) return;
            const {items,templates} = await request(url());
            if (path !== folder) return;
            display(items);
            if (data?.action === 'schedule') editor.close();
            options('template','Choose template',templates.map(item => [item.id,item.name]),'campaignTemplates');
            status.textContent = notice;
        } catch (error) { if (path === folder) status.textContent = error.message; }
    }

    form.oninput = event => { if (event.target !== field('confirm')) reset(); };
    previewButton.onclick = async () => {
        reset();
        const current = serial;
        status.textContent = 'Checking eligibility…';
        try {
            const preview = await request(url(),{action:'preview',...Object.fromEntries(new FormData(form))});
            if (current !== serial) return;
            const count = preview.members.length;
            if (!count || count > 100) throw new Error(count + ' eligible subscribers. Select a list or tag with 1–100 recipients.');
            revision = preview.revision;
            byId('campaignSummary').textContent = [preview.mode === 'smtp' ? 'LIVE SMTP' : 'Capture',preview.from,preview.subject,
                count + ' recipients'].join(' · ');
            byId('campaignRecipients').textContent = preview.members.join(', ');
            review.disabled = review.hidden = false;
            status.textContent = '';
            review.scrollIntoView({block:'nearest'});
        } catch (error) { if (current === serial) status.textContent = error.message; }
    };
    form.onsubmit = event => {
        event.preventDefault();
        if (!revision || !field('confirm').checked) return;
        const data = Object.fromEntries(new FormData(form));
        data.start = Math.floor(new Date(data.start).getTime() / 1000);
        void update({action:'schedule',...data,revision});
    };
    return (path,settings) => {
        reset();
        if (folder !== path) {
            form.reset();
            display([]);
        }
        folder = path;
        editor.allow(settings.writable);
        field('template').disabled = true;
        options('reference','Choose connection',Object.entries(settings.connections)
            .filter(([,item]) => ['capture','smtp'].includes(item.mode)).map(([id,item]) => [id,item.name]),'campaignConnections');
        void update();
    };
}
