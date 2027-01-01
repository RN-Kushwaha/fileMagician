import { byId, notify } from '../../../Shared/Scripts/api.js';
import { node, line, field, action, hint, section, records, options } from './workbench-controls.js';
import { recovery } from './recovery.js';
import { plans } from './object-plans.js';
import { catalog, health } from './inspection.js';
import { compareSchemas } from './schema-compare.js';
import { library, dashboard, chart, save } from './query-library.js';

export function startWorkbench(context) {
    const dialog = byId('dbWorkbench');
    const panel = byId('dbWorkPanel');
    const nav = byId('dbWorkNav');
    const status = byId('dbWorkStatus');
    const close = dialog.querySelectorAll('[data-dismiss]');
    let pending, locked = false;
    close.forEach(button=>button.onclick=()=>dialog.close());
    dialog.oncancel = event=>{ if (locked) event.preventDefault(); };
    dialog.onclose = () => {
        pending?.abort();
        panel.replaceChildren();
    };
    function lock(value) {
        locked = nav.inert = panel.inert = value;
        close.forEach(button=>button.disabled=value);
    }
    return (id,initial,data) => {
        const profile = context.profiles.get(id);
        if (!profile) return;
        byId('dbWorkSource').textContent = context.profileLabel(profile);
        dialog.showModal();
        function view(name,entry) {
            if (locked) return;
            pending?.abort();
            const {signal} = pending = new AbortController();
            panel.replaceChildren();
            panel.parentElement.scrollTop = 0;
            for (const button of nav.children) {
                const active = button.dataset.view===(['save','chart'].includes(name)?'library':name);
                button.classList.toggle('primary',active);
                button.setAttribute('aria-pressed',String(active));
                button.onclick = () => view(button.dataset.view);
            }
            const message = (text='',error=false) => {
                if (signal.aborted) return;
                status.textContent = text;
                status.classList.toggle('databaseError',error);
            };
            const request = (operation,args={},connection=id) => context.query(operation,{...args,connection},signal);
            const run = async (task,writing=false) => {
                if (signal.aborted || locked) return;
                if (writing) lock(true);
                try { await task(); }
                catch (error) { message(error.message,true); }
                finally { if (writing) lock(false); }
            };
            const open = sql => {
                dialog.close();
                context.reuse(id,sql);
            };
            message();
            const transfer = mode=>{
                if (locked || signal.aborted || context.profiles.get(id)!==profile) return;
                dialog.close();
                context.openTransfer(profile,mode);
            };
            const render = {activity,access,catalog,health,plans,recovery,compare:compareSchemas,library,dashboard,save,chart}[name];
            void run(()=>render({...context,profile,panel,view,transfer,signal,message,request,run,open,entry}));
        }
        view(initial,data);
    };
}

function serverHistory({panel,request,run,signal,readonly,profile}) {
    const alert = hint(panel,'');
    alert.setAttribute('role','status');
    const saved = section(panel,'Server history · '+profile.historyDays+' days',false);
    hint(saved,'Up to 5,000 samples. Query fingerprints group reads without saving SQL, parameters or results. Alerts refresh with activity. Set a count to zero to disable it.');
    const form = line(saved);
    const fields = {};
    for (const [key,label,max] of [['slowMs','Slow read (ms)',1800000],['slowCount','Slow read count',5000],['errorCount','Failure count',5000],['minutes','Lookback (minutes)',1440]]) {
        const input = fields[key] = field(form,label,'number');
        input.min = key.endsWith('Count')?'0':'1';
        input.max = String(max);
        input.disabled = readonly;
    }
    if (!readonly) action(form,'Save alerts',()=>load('saveAlerts'));
    const summary = node(saved,'div');
    const controls = line(saved);
    const kind = field(controls,'Sample type',[['All',''],['Reads','query'],['Activity counters','activity']]);
    let offset = 0, initialized = false, version = 0;
    const target = node(saved,'div');
    const load = (op='reportHistory',page=0)=>run(async()=>{
        const current = ++version;
        const args = {kind:kind.value,offset:page};
        if (op==='saveAlerts') for (const [key,input] of Object.entries(fields)) args[key] = input.value;
        const {items,total,queries,rules,alerts} = await request(op,args);
        if (signal.aborted || current!==version) return;
        if (!initialized || op==='saveAlerts') {
            for (const [key,input] of Object.entries(fields)) input.value = rules[key];
            initialized = true;
        }
        alert.textContent = alerts.length ? alerts.join(' · ')+' in the last '+rules.minutes+' min' :
            rules.slowCount || rules.errorCount ? 'No active query alerts.' : 'Query alerts off';
        alert.classList.toggle('databaseError',!!alerts.length);
        summary.replaceChildren();
        records(section(summary,'Slow reads · top 50 by frequency'),queries,'No matching query fingerprints.');
        target.replaceChildren();
        records(target,items.map(item=>({time:new Date(item.at*1000).toLocaleString(),type:item.kind,ms:item.ms,
            status:item.status,fingerprint:item.fingerprint,...item.metrics})));
        offset = page;
        back.disabled = offset===0;
        next.disabled = offset+100>=total;
        count.textContent = items.length ? (offset+1)+'–'+(offset+items.length)+' of '+total : 'No samples';
    },op!=='reportHistory');
    kind.onchange = ()=>load();
    action(controls,'Refresh history',()=>load());
    const back = action(controls,'Previous samples',()=>load('reportHistory',Math.max(0,offset-100)));
    const count = hint(controls,'');
    const next = action(controls,'Next samples',()=>load('reportHistory',offset+100));
    back.disabled = next.disabled = true;
    if (!readonly) {
        const confirm = field(controls,'Confirm clear','checkbox');
        const clear = action(controls,'Clear server history',()=>{
            if (confirm.checked) load('clearHistory');
            confirm.checked = false;
            clear.disabled = true;
        });
        clear.disabled = true;
        confirm.onchange = ()=>{ clear.disabled = !confirm.checked; };
    }
    saved.ontoggle = ()=>{ if (saved.open) load(); };
    return ()=>load('reportHistory',offset);
}

async function activity({panel,profile,request,message,signal,timings,readonly,run}) {
    const controls = line(panel);
    const interval = field(controls,'Refresh',[['Manual','0'],['5 seconds','5'],['15 seconds','15'],['1 minute','60']]);
    const refresh = action(controls,'Refresh now',sample,true);
    const find = field(controls,'Filter activity','search');
    const metrics = node(panel,'div');
    const history = [];
    const trend = section(panel,'Recent samples',false);
    const reads = section(panel,'Query duration history',false);
    const tools = line(reads);
    const threshold = field(tools,'Minimum duration',[['All reads','0'],['Over 100 ms','100'],['Over 1 second','1000'],['Over 5 seconds','5000']]);
    action(tools,'Clear timings',()=>{ timings.delete(profile); renderHistory(); });
    hint(reads,'Latest 100 reads on this page, including network time. No SQL, parameters or result values are saved.');
    const plot = node(reads,'div');
    function renderHistory() {
        plot.replaceChildren();
        const samples = (timings.get(profile) || []).filter(item=>item.ms>=+threshold.value);
        if (!samples.length) return hint(plot,'No reads in this range yet.');
        const max = Math.max(1,...samples.map(item=>item.ms));
        const sorted = samples.map(item=>item.ms).sort((a,b)=>a-b);
        hint(plot,samples.length+' reads · Median '+sorted[Math.floor(sorted.length/2)]+' ms · 95th percentile '+sorted[Math.ceil(sorted.length*.95)-1]+' ms');
        for (const item of samples) {
            const row = line(plot);
            const meter = node(row,'meter');
            meter.max = max;
            meter.value = item.ms;
            meter.setAttribute('aria-label',item.kind+' duration in milliseconds');
            hint(row,[item.time,item.kind,item.ms+' ms',item.outcome,item.fingerprint].filter(Boolean).join(' · '));
        }
    }
    threshold.onchange = renderHistory;
    renderHistory();
    const monitor = profile.historyDays && serverHistory({panel,request,run,signal,readonly,profile});
    const list = node(panel,'div');
    const locks = node(panel,'div');
    const notice = hint(panel,'');
    let timer, last;
    function schedule() {
        clearTimeout(timer);
        if (!signal.aborted && !document.hidden && +interval.value) timer = setTimeout(sample,+interval.value*1000);
    }
    function filter() {
        if (!last) return;
        const matches = row=>Object.values(row).some(v=>String(v).toLowerCase().includes(find.value.toLowerCase()));
        for (const [target,title,rows,empty] of [[list,'Active sessions',last.sessions,'No matching active sessions.'],
            [locks,'Locks and blockers',last.locks,'No matching locks.']]) {
            const visible = rows.filter(matches);
            target.replaceChildren();
            if (last.sqlite) continue;
            records(section(target,title+' · '+visible.length),visible,empty);
        }
    }
    async function sample() {
        if (refresh.disabled || signal.aborted) return;
        clearTimeout(timer);
        refresh.disabled = true;
        message('Sampling activity…');
        try {
            const snapshot = await request('activity');
            if (signal.aborted) return;
            if (monitor) void monitor();
            last = {...snapshot,sqlite:Object.hasOwn(snapshot.metrics,'Journal')};
            const time = new Date().toLocaleTimeString();
            const values = Object.entries(snapshot.metrics).map(([key,value])=>[key,
                typeof value==='string' && /^\d+$/.test(value)?BigInt(value).toLocaleString():value]);
            metrics.replaceChildren();
            const dl = node(metrics,'dl');
            for (const [key,value] of values) {
                node(dl,'dt',key);
                node(dl,'dd',value);
            }
            history.unshift({time,...snapshot.metrics});
            if (history.length>30) history.pop();
            trend.querySelector('.dbGrid')?.remove();
            records(trend,history);
            find.parentElement.hidden = last.sqlite;
            filter();
            const scope = profile.driver==='pgsql'?'Database counters and sessions, schema locks.':'Server counters, sessions and locks for this database.';
            notice.textContent = last.sqlite?snapshot.warnings.join(' '):
                [scope,'Up to 100 sessions and locks per source. Statement text is withheld.',...snapshot.warnings].join(' ');
            message('Sampled at '+time+' · '+history.length+' samples');
        } catch (error) {
            interval.value = '0';
            message(error.message+' Refresh paused.',true);
        } finally { refresh.disabled = false; schedule(); }
    }
    interval.onchange = schedule;
    find.oninput = filter;
    document.addEventListener('visibilitychange',schedule,{signal});
    signal.addEventListener('abort',()=>clearTimeout(timer),{once:true});
    await sample();
}

async function access({panel,profile,request,readonly,table,message,run,signal}) {
    const controls = line(panel);
    const relation = field(controls,'Table',profile.tables,table());
    const refresh = action(controls,'Reload access',load);
    const body = node(panel,'div');
    function load() {
        void run(async()=>{
            body.replaceChildren();
            message('Reading privileges…');
            refresh.disabled = relation.disabled = true;
            try {
                const data = await request('access',{table:relation.value});
                if (signal.aborted) return;
                message('Connected as '+data.identity);
                hint(body,data.notice);
                if (data.engine==='sqlite') return;
                records(section(body,'Direct grants · '+relation.value),data.grants,'No visible direct grants.');
                if (!data.editable) return;
                records(section(body,'Inherited table grants · visible paths',false),data.inherited || [],'No visible role paths. Effective access may differ.');
                const pg = data.engine==='pgsql';
                const defaults = section(body,pg?'Default privileges for new objects':'Default roles at login',false);
                hint(defaults,pg?'Explicit defaults by creator and scope. Current objects keep their existing grants.':'Session role changes and server activation rules may override these defaults.');
                records(defaults,data.defaults,'No explicit defaults visible.');
                if (pg) records(section(body,'Object owners and current role rights',false),data.owners);
                const accounts = section(body,'Accounts · '+data.accounts.length,false);
                const find = field(line(accounts),'Find accounts','search');
                const results = node(accounts,'div');
                find.oninput = () => {
                    results.replaceChildren();
                    records(results,data.accounts.filter(row=>[row.name,row.host,row.kind].join(' ').toLowerCase().includes(find.value.toLowerCase()))
                        .map(({name,host,kind})=>({name,host,kind})),'No matching accounts.');
                };
                find.oninput();
                records(section(body,'Role memberships · '+data.memberships.length,false),data.memberships,'No visible memberships.');
                if (!readonly) editor(data);
            } finally { refresh.disabled = relation.disabled = false; }
        });
    }
    function editor(data) {
        const box = section(body,'Change access');
        const labels = items=>items.map(row=>[row.name+(row.host?'@'+row.host:'')+' · '+row.kind,row.id]);
        const controls = line(box);
        const kind = field(controls,'Action',[['Grant privileges','grant'],['Revoke privileges','revoke'],['Create user','createUser'],
            ['Create role','createRole'],['Assign role','assign'],['Remove role','unassign'],['Rotate password','rotate'],['Lock login','lock'],...(data.accounts.some(row=>row.kind==='Locked login')?[['Unlock login','unlock']]:[]),['Grant '+(data.engine==='pgsql'?'schema usage':'database read'),'grantScope'],['Revoke '+(data.engine==='pgsql'?'schema usage':'database read'),'revokeScope']]);
        const target = field(controls,'Account',labels(data.accounts));
        const role = field(controls,'Role',labels(data.accounts.filter(row=>['Role','Locked / role'].includes(row.kind))));
        const name = field(controls,'New account name','text');
        const host = field(controls,'Login host','text','localhost');
        const rights = line(box);
        const checks = data.rights.map(right=>field(rights,right,'checkbox',right));
        const warning = hint(box,'');
        const buttons = line(box);
        const review = action(buttons,'Review SQL',()=>submit(false),true);
        const sql = node(box,'pre');
        const confirm = line(box);
        const password = field(confirm,'New password','password');
        password.minLength = 14;
        password.maxLength = 128;
        const apply = action(confirm,'Apply access change',()=>submit(true),true);
        let reviewed;
        function invalidate() {
            reviewed = null;
            confirm.hidden = sql.hidden = true;
            sql.textContent = password.value = '';
            message('Connected as '+data.identity);
        }
        function update() {
            invalidate();
            const create = kind.value.startsWith('create');
            const membership = kind.value.endsWith('assign');
            options(target,labels(data.accounts.filter(row=>kind.value==='unlock'?row.kind==='Locked login':!(membership || ['lock','rotate'].includes(kind.value)) || row.kind==='Login')),target.value);
            role.parentElement.hidden = !membership;
            name.parentElement.hidden = !create;
            target.parentElement.hidden = create;
            rights.hidden = !['grant','revoke'].includes(kind.value);
            password.parentElement.hidden = !['createUser','rotate'].includes(kind.value);
            host.parentElement.hidden = data.engine==='pgsql' || kind.value!=='createUser';
            warning.textContent = kind.value==='unlock'?'Re-enables this account across the server. Confirm its privileges first.'
                : kind.value==='lock' ? 'Stops future logins across this server. Unlock requires a server allowlist or native account tools.'
                : kind.value.endsWith('Scope') ? 'Affects the entire selected schema or database. Review the target carefully.'
                : create || membership || kind.value==='rotate'
                ? 'Server-wide change. Membership may grant access to other databases. New passwords require 14–128 printable ASCII characters.'
                : 'Only the selected table is affected. This does not grant schema access or grant options.';
        }
        kind.onchange = update;
        controls.oninput = rights.oninput = invalidate;
        update();
        function submit(write) {
            void run(async()=>{
                review.disabled = apply.disabled = controls.inert = rights.inert = true;
                try {
                    const args = {table:relation.value,action:kind.value,role:role.value,account:target.value,
                        name:name.value,host:host.value,rights:JSON.stringify(checks.filter(c=>c.checked).map(c=>c.value))};
                    if (!write) {
                        invalidate();
                        message('Reviewing privileges…');
                        reviewed = await request('accessPreview',args);
                        sql.textContent = reviewed.sql;
                        confirm.hidden = sql.hidden = false;
                        message('Review the account and scope before applying.');
                        confirm.scrollIntoView({block:'nearest'});
                    } else {
                        message('Applying access change…');
                        await request('accessApply',{...args,preview:reviewed.token,password:password.value});
                        invalidate();
                        message('Access change applied.');
                        notify('Access change applied.');
                        setTimeout(()=>{ if (!signal.aborted) load(); },0);
                    }
                } finally {
                    review.disabled = apply.disabled = controls.inert = rights.inert = false;
                    if (write) password.value = '';
                }
            },write);
        }
    }
    relation.onchange = load;
    load();
}
