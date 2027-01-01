import { request } from '../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';
import { formatDateTime } from '../../../Shared/Scripts/datetime.js';
import { action, field, node, options } from './workbench-controls.js';

export async function startBackups(root,signal) {
    const select = root.querySelector('#backupConnection');
    const panel = root.querySelector('[data-backup-panel]');
    const message = (text='') => { root.querySelector('[role=status]').textContent = text; };
    const send = (operation,args={}) => request(routeUrl('databaseApi'),{connection:select.value,operation,...args},{signal});
    async function run(task) {
        if (signal.aborted || panel.inert) return;
        panel.inert = select.disabled = true;
        panel.setAttribute('aria-busy','true');
        try { await task(); }
        catch (error) { if (!signal.aborted) message(error.message); }
        finally {
            panel.inert = false;
            select.disabled = !select.options.length;
            panel.removeAttribute('aria-busy');
        }
    }
    await run(async()=>{
        const {connections} = await send('connections');
        const profiles = connections.filter(item=>item.backups);
        if (!profiles.length) {
            message('Set backupRoot to the absolute workspace path in an FM_DATABASES profile to enable private backups.');
            return;
        }
        options(select,profiles.map(p=>[p.name+' · '+p.schema,p.id]));
        const load = async()=>{
            panel.replaceChildren();
            message('Loading backup settings…');
            await showBackups(panel,profiles.find(p=>p.id===select.value),send,signal,message,run,true);
        };
        select.onchange = ()=>run(load);
        await load();
    });
}

export async function showBackups(panel,profile,send,signal,message,run,settings=false) {
    const body = node(panel,'div','','storageOverview storageUsage');
    const button = (parent,label,task,primary=false)=> action(parent,label,()=>run(task,true),primary);
    const sqlite = profile.driver==='sqlite';
    const render = ({policy,last,archives,tool,recovery,warning,notice,protected:tested})=>{
        if (signal.aborted) return;
        body.replaceChildren();
        if (settings) {
            const form = node(body,'form','','storageCard');
            node(form,'h3','Schedule and retention');
            const interval = field(form,'Back up', [['Off','0'],['Hourly','60'],['Every 6 hours','360'],['Every 12 hours','720'],['Daily','1440'],['Weekly','10080']],String(policy.minutes));
            const keep = field(form,'Scheduled copies to keep','number',policy.keep);
            const days = field(form,'Maximum age in days','number',policy.days);
            for (const input of [keep,days]) Object.assign(input,{min:'1',max:input===keep?'30':'365',required:true});
            node(form,'p','Rotation may keep one extra tested copy. Manual copies stay until removed.');
            const enabled = field(form,' Allow restores from saved backups','checkbox');
            enabled.checked = policy.restore;
            enabled.disabled = !recovery && !policy.restore;
            node(form,'p',sqlite?'Restore creates a new SQLite file.':recovery?'Restores require confirmation and a new database on the isolated server.':'Configure a trusted source, restore tool and isolated account first.');
            const submit = node(form,'button','Save backup settings','primary');
            submit.type = 'submit';
            form.onsubmit = event=>{
                event.preventDefault();
                run(async()=>{
                    render(await send('backupPolicy',{minutes:interval.value,keep:keep.value,days:days.value,restore:enabled.checked?'1':'0',revision:policy.revision}));
                    message('Backup settings saved.');
                },true);
            };
            const status = node(body,'section','','storageCard');
            node(status,'h3',tool || 'Native tool unavailable');
            node(status,'p',last?'Last scheduled run · '+formatDateTime(last.at)+' · '+last.status:'No scheduled runs yet.');
            node(status,'p','Use cron every five minutes with the site’s FM_ROOT, FM_STATE and FM_DATABASES.');
            node(status,'code','php /absolute/path/to/index.php --database-backups','storageEmail');
            node(status,'p','Store an independent copy off this server. Treat native archives as sensitive.');
        }
        const list = node(body,'section','','storageCard storageUsage');
        node(list,'h3','Private archives');
        if (notice) node(list,'p',notice);
        if (warning) node(list,'p',warning).role = 'alert';
        if (!settings) node(list,'p','Manage scheduling and recovery in Settings → Database backups.');
        if (tool) button(list,'Back up now',async()=>{
            message('Creating and checking a native backup…');
            render(await send('saveBackup'));
            message('Private backup saved.');
        },true);
        if (!archives.length) node(list,'p','No saved backups for this connection.');
        for (const item of archives) {
            const archive = item.id;
            const details = node(list,'details');
            node(details,'summary',formatDateTime(item.at)+' · '+(tested?.id===archive?'Restore-tested':item.registered?'Registered':item.scheduled?'Scheduled':'Manual')+' · '+item.bytes.toLocaleString()+' bytes');
            node(details,'p','SHA-256 · '+item.sha256,'storageEmail');
            const actions = node(details,'div','','toolbar');
            button(actions,'Download',async()=>{
                const {download} = await import('./database-tools.js');
                const file = await send('openBackup',{archive});
                if (!signal.aborted) download(profile.id,file.transfer);
            });
            if (!item.scheduled && !item.registered) button(actions,'Remove',async()=>{
                if (!window.confirm('Permanently remove the manual backup from '+formatDateTime(item.at)+'?')) return;
                render(await send('removeBackup',{archive,confirm:item.sha256}));
                message('Manual backup removed.');
            });
            if (item.trusted===false) node(details,'p','Download only. This source was not marked trusted when the backup was taken.');
            if (!policy.restore || !recovery || item.trusted===false) continue;
            const path = sqlite && field(details,'New SQLite file','text');
            const review = node(details,'div');
            button(actions,'Review restore',async()=>{
                message('Verifying the saved archive…');
                review.replaceChildren();
                const check = await send('prepareRecovery',{archive,...(sqlite?{destination:path.value}:{})});
                if (signal.aborted) return;
                const {transfer,destination} = check;
                if (path) path.disabled = true;
                actions.hidden = true;
                node(review,'p',sqlite?check.detail:'Isolated server · 127.0.0.1 port '+check.port+' · '+check.owner+(check.registered?'':' · '+check.count.toLocaleString()+' rows'));
                if (check.registered) node(review,'p','Registered archive. Only its digest and the restored catalog can be checked. Original rows, owners and permissions cannot be verified.');
                else if (!sqlite) accessReview(review,check);
                node(review,'p','New destination · '+destination,'storageEmail');
                const confirm = field(review,'Type the new destination to confirm','text');
                const row = node(review,'div','','toolbar');
                const apply = button(row,check.registered?'Restore and inspect':'Restore and verify',async()=>{
                    message('Restoring and checking the new copy…');
                    row.replaceChildren();
                    confirm.disabled = true;
                    try {
                        const result = await send('restoreRecovery',{transfer,preview:check.review,confirm:confirm.value});
                        if (result.catalog) render(result.catalog);
                        message(result.destination+' · '+result.status+' '+(result.warning||''));
                    } catch (error) {
                        node(review,'p','Restore incomplete. Inspect any new copy before retrying.');
                        throw error;
                    } finally {
                        actions.hidden = false;
                        if (path) path.disabled = false;
                    }
                },true);
                apply.disabled = true;
                confirm.oninput = ()=>{ apply.disabled = confirm.value!==destination; };
                button(row,'Cancel',async()=>{
                    await send('cancelTransfer',{transfer});
                    review.replaceChildren();
                    actions.hidden = false;
                    if (path) path.disabled = false;
                    message('Review cancelled. The saved archive is unchanged.');
                });
                message('Review the destination before continuing.');
            });
        }
    };
    render(await send('backupCatalog'));
    message();
}

export function accessReview(parent,check) {
    node(parent,'p',check.sequences.length+' sequences · '+check.dependencies.length+' dependency checks. Only the isolated copy is created. Apply original permissions separately after administrator review.');
    if (check.accessPlan.length) {
        const permissions = node(parent,'details');
        node(permissions,'summary','Review ownership and grants');
        node(permissions,'p','Visible privileges only. Verify the destination, existing roles, inherited permissions and default grants before applying. These statements are never run by the app.');
        node(permissions,'pre',check.accessPlan.join('\n'),'storageEmail').tabIndex = 0;
    }
}
