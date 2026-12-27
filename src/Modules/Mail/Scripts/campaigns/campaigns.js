import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';

export function mountCampaigns() {
    const panel = byId('mailCampaigns');
    const form = byId('campaignForm');
    const field = key => form.elements.namedItem(key);
    const status = byId('campaignStatus');
    const review = byId('campaignReview');
    let folder, revision, serial = 0;
    const url = () => routeUrl('formInbox',{view:'campaigns',folder});
    const reset = () => {
        ++serial;
        field('confirm').checked = false;
        review.disabled = review.hidden = true;
        revision = '';
    };

    function row(item) {
        const li = document.createElement('li');
        li.textContent = [item.subject,item.list,item.mode,item.state,new Date(item.start * 1000).toLocaleString(),
            item.count + ' recipients',item.pending + ' pending'].join(' · ');
        if (['scheduled','paused','preparing'].includes(item.state)) {
            const control = (label,state) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = label;
                button.onclick = () => {
                    if (state === 'cancelled' && !confirm('Cancel all remaining messages for this campaign?')) return;
                    void update({action:'change',id:item.id,state});
                };
                li.append(' ',button);
            };
            if (item.state === 'scheduled') control('Pause','paused');
            if (item.state === 'paused') control('Resume','scheduled');
            control('Cancel','cancelled');
        }
        return li;
    }

    async function update(data) {
        const path = folder;
        reset();
        try {
            const notice = data ? (await request(url(),data)).notice : '';
            if (path !== folder) return;
            const {items,templates} = await request(url());
            if (path !== folder) return;
            byId('campaignRows').replaceChildren(...items.map(row));
            field('template').replaceChildren(new Option('Choose template',''),...templates.map(item => new Option(item.name,item.id)));
            status.textContent = notice || (items.length ? '' : 'No campaigns.');
        } catch (error) { if (path === folder) status.textContent = error.message; }
    }

    form.oninput = event => { if (event.target !== field('confirm')) reset(); };
    byId('campaignPreview').onclick = async () => {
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
        } catch (error) { if (current === serial) status.textContent = error.message; }
    };
    form.onsubmit = event => {
        event.preventDefault();
        if (!revision || !field('confirm').checked) return;
        const data = Object.fromEntries(new FormData(form));
        data.start = Math.floor(new Date(data.start).getTime() / 1000);
        void update({action:'schedule',...data,revision});
    };
    panel.ontoggle = () => { if (panel.open) void update(); };
    byId('campaignReload').onclick = () => update();
    return (path,settings) => {
        reset();
        panel.hidden = !settings.writable;
        if (folder !== path) {
            form.reset();
            byId('campaignRows').replaceChildren();
        }
        folder = path;
        field('reference').replaceChildren(new Option('Choose connection',''),...Object.entries(settings.connections)
            .filter(([,item]) => ['capture','smtp'].includes(item.mode)).map(([id,item]) => new Option(item.name,id)));
        if (panel.open && !panel.hidden) void update();
    };
}
