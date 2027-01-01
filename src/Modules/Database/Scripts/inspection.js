import { enginePlans } from './engine-plans.js';
import { showGeometry } from './rich-values.js';
import { node, line, field, action, hint, section, records, grid } from './workbench-controls.js';

export async function catalog({panel,request,profile,message,signal,open,run,entry=0,view}) {
    message('Loading views and columns…');
    const inventory = await request('inventory',{inventoryPage:entry});
    if (signal.aborted) return;
    const views = section(panel,'Views · '+inventory.views.length,inventory.views.length>0);
    if (entry || inventory.truncated) {
        const nav = line(panel);
        panel.prepend(nav);
        action(nav,'Previous objects',()=>view('catalog',entry-1)).disabled = !entry;
        hint(nav,'Catalog page '+(entry+1));
        action(nav,'Next objects',()=>view('catalog',entry+1)).disabled = !inventory.truncated || entry>=199;
    }
    if (!inventory.views.length) hint(views,'No visible views.');
    else {
        const controls = line(views);
        const pick = field(controls,'View',inventory.views.map(row=>[row.name+' · '+row.kind,row.name]));
        let page = 1;
        const show = number=>run(async()=>{
            message('Reading view…');
            controls.inert = true;
            try {
                const result = await request('viewRows',{table:pick.value,page:number});
                if (signal.aborted) return;
                output.replaceChildren();
                grid(output,result.columns.map(c=>c.name),result.rows);
                page = number;
                back.disabled = page===1;
                next.disabled = !result.hasNext;
                message('Read-only view · Page '+page+' · '+result.rows.length+(result.rows.length===1?' row':' rows'));
            } finally { controls.inert = false; }
        });
        action(controls,'Browse view',()=>show(1),true);
        const back = action(controls,'Previous',()=>show(page-1));
        const next = action(controls,'Next',()=>show(page+1));
        const output = node(views,'div');
        pick.onchange = ()=>{ back.disabled = next.disabled = true; output.replaceChildren(); };
        pick.onchange();
    }
    records(section(panel,'Other objects · '+inventory.objects.length,false),inventory.objects.map(({name,kind})=>({name,kind})),'No additional objects visible.');
    const box = section(panel,'Find tables, columns and values');
    const controls = line(box);
    const filter = field(controls,'Table or column','search');
    const term = field(controls,'Value contains','search');
    term.maxLength = 256;
    const check = action(controls,'Search selected',()=>run(search),true);
    const selected = new Map();
    const count = hint(box,'');
    const stop = action(line(panel),'Stop after this field',()=>{ stopping = stop.disabled = true; });
    let stopping = false;
    stop.hidden = true;
    const matches = node(box,'div');
    const output = node(box,'div');
    const quote = name => {
        const mark = ['pgsql','sqlite'].includes(profile.driver)?'"':String.fromCharCode(96);
        return mark+name.replaceAll(mark,mark+mark)+mark;
    };
    let page = 0, generation = 0, timer;
    const paging = line(box);
    const back = action(paging,'Previous fields',()=>list(page-1));
    const next = action(paging,'Next fields',()=>list(page+1));
    const sync = () => {
        count.textContent = selected.size+' of 32 selected · Text uses a partial match. Other fields use equality.';
        check.disabled = !selected.size || !term.value;
    };
    async function list(number=0) {
        const current = ++generation;
        back.disabled = next.disabled = true;
        matches.replaceChildren();
        let data;
        try { data = await request('catalogColumns',{search:filter.value,page:number}); }
        catch (error) { if (current===generation) message(error.message,true); return; }
        if (current!==generation || signal.aborted) return;
        page = number;
        back.disabled = !page;
        next.disabled = !data.more;
        hint(matches,'Page '+(page+1)+' · '+data.fields.length+' fields'+(data.more?' · More available':''));
        const group = node(matches,'div','','toolbar');
        for (const {relation:table,field_name:column,field_type:type} of data.fields) {
            const pair = {table,column,type};
            const key = JSON.stringify([table,column]);
            const label = node(group,'label');
            const input = node(label,'input');
            input.type = 'checkbox';
            input.checked = selected.has(key);
            label.append(pair.table+'.'+pair.column+' · '+pair.type);
            input.onchange = () => {
                if (input.checked && selected.size>=32) { input.checked=false; return message('Select up to 32 columns.',true); }
                if (input.checked) selected.set(key,pair);
                else selected.delete(key);
                sync();
            };
        }
        sync();
    }
    filter.oninput = ()=>{
        ++generation;
        clearTimeout(timer);
        timer = setTimeout(()=>list(),200);
    };
    signal.addEventListener('abort',()=>clearTimeout(timer),{once:true});
    term.oninput = sync;
    action(controls,'Clear',()=>{ selected.clear(); list(); output.replaceChildren(); });
    message('Choose columns before searching data.');
    await list();
    async function search() {
        output.replaceChildren();
        box.inert = true;
        stopping = stop.hidden = stop.disabled = false;
        try {
            for (const {table,column,type} of selected.values()) {
                if (signal.aborted) return;
                if (stopping) return message('Value search stopped.');
                message('Searching '+table+'.'+column+'…');
                const operator = /text|char|clob/i.test(type)?'contains':'equals';
                let data;
                try { data = await request('rows',{table,filters:JSON.stringify([{column,operator,value:term.value}])}); }
                catch (error) {
                    if (signal.aborted) return;
                    hint(output,table+'.'+column+' · '+error.message);
                    continue;
                }
                const result = section(output,table+'.'+column+' · '+data.rows.length+(data.hasNext?'+':'')+(data.rows.length===1?' match':' matches'),!!data.rows.length);
                grid(result,data.columns.map(c=>c.name),data.rows);
                const like = operator==='contains';
                if (!/[%_\\]/.test(term.value) && data.rows.length) {
                    const value = (like?'%':'')+term.value.replaceAll("'","''")+(like?'%':'');
                    action(line(result),'Open filtered query',()=>open('SELECT * FROM '+quote(table)+' WHERE '+quote(column)+(like?' LIKE ':' = ')+"'"+value+"' LIMIT 25;"));
                }
            }
            message('Search complete · Up to 25 rows per column');
        } finally { box.inert = false; stop.hidden = true; }
    }
}

function samples(parent,special,request,run,signal) {
    if (special.routines.length) {
        const stats = section(parent,'Routine diagnostics',false);
        hint(stats,'Call counters require function tracking on the server. Times include nested calls. Self time excludes them.');
        records(stats,special.routines);
    }
    for (const temporal of [true,false]) {
        const items = temporal ? special.history : special.geometry;
        if (!items.length) continue;
        const box = section(parent,temporal?'Browse version history':'Spatial preview');
        const controls = line(box);
        const pick = field(controls,temporal?'System-versioned table':'Geometry column',items.map((item,i)=>
            [temporal?item:item.relation+'.'+item.field,String(i)]));
        const mode = temporal && field(controls,'History by',[['UTC timestamp','timestamp'],['Transaction ID','transaction'],['All versions','all']]);
        const tx = temporal && field(controls,'Transaction ID','text');
        const at = temporal && field(controls,'As of · UTC','datetime-local',new Date().toISOString().slice(0,19));
        const retention = temporal && field(controls,'Count older versions','checkbox');
        if (at) {
            at.step = '1';
            mode.onchange = ()=>{
                at.parentElement.hidden = mode.value!=='timestamp';
                tx.parentElement.hidden = mode.value!=='transaction';
                retention.parentElement.hidden = mode.value==='all';
            };
            mode.onchange();
        }
        else hint(box,'Coordinates stay on this device. Use longitude and latitude data. Preview order may change between pages.');
        const output = node(box,'div');
        let page = 1;
        const show = number=>run(async()=>{
            const item = items[+pick.value];
            const args = temporal ? {table:item,retention:retention.checked?'1':'0',historyMode:mode.value,asOf:mode.value==='transaction'?tx.value.trim():at.value+(at.value.length===16?':00':'')} : {table:item.relation,field:item.field};
            controls.inert = true;
            output.replaceChildren();
            hint(output,'Reading sample…');
            try {
                const result = await request('sample',{...args,page:number});
                if (signal.aborted) return;
                page = number;
                output.replaceChildren();
                hint(output,'Page '+page+' · Read only');
                if (temporal) {
                    hint(output,(result.transaction?'Transaction':'Timestamp')+' period · '+result.start+' → '+result.end);
                    if (result.stats.length) {
                        records(output,result.stats);
                        hint(output,'Older versions ended before the cutoff. This preview keeps all history.');
                    }
                    if (result.retentionSql) {
                        const review = section(output,'Review history deletion SQL',false);
                        hint(review,'This permanently deletes history. Verify your backup before running the SQL.');
                        node(review,'pre',result.retentionSql).tabIndex = 0;
                    }
                    grid(output,result.columns.map(c=>c.name),result.rows);
                }
                else {
                    if (!result.records.length) hint(output,'No non-null geometries.');
                    for (const [index,row] of result.records.entries()) {
                        const feature = section(output,'Geometry '+((page-1)*25+index+1)+' · SRID '+row.srid,index===0);
                        if (!row.geo) hint(feature,'Geometry exceeds 64 KiB.');
                        else if (![0,4326].includes(+row.srid)) hint(feature,'Transform to WGS 84 before plotting.');
                        else {
                            try { showGeometry(feature,row.geo); }
                            catch (error) { hint(feature,error.message); }
                        }
                    }
                }
                back.disabled = page===1;
                next.disabled = !result.hasNext;
            } catch (error) { output.replaceChildren(); throw error; }
            finally { controls.inert = false; }
        });
        action(controls,temporal?'Read snapshot':'Preview shapes',()=>show(1),true);
        const back = action(controls,'Previous',()=>show(page-1));
        const next = action(controls,'Next',()=>show(page+1));
        controls.oninput = ()=>{ back.disabled = next.disabled = true; output.replaceChildren(); };
        controls.oninput();
    }
}

export async function health({panel,request,profile,table,readonly,run,signal,message}) {
    const sqlite = profile.driver==='sqlite';
    const pg = profile.driver==='pgsql';
    const controls = line(panel);
    action(controls,'Refresh health',()=>run(()=>load(false)),true);
    if (sqlite) action(controls,'Check integrity and references',()=>run(()=>load(true)));
    const summary = node(panel,'div');
    const actions = section(panel,'Maintenance');
    async function load(check) {
        message('Reading database health…');
        controls.inert = true;
        try {
            const result = await request('health',{check:check?'1':'0'});
            if (signal.aborted) return;
            summary.replaceChildren();
            if (check) records(section(summary,'SQLite quick check and foreign key violations'),result.checks);
            records(section(summary,sqlite?'Storage and journal':'Largest tables · up to 100'),result.health);
            records(section(summary,sqlite?'Foreign keys to review for indexing':'Index activity · up to 100',false),result.indexes,
                sqlite?'No uncovered leading foreign key fields found.':'Index counters are unavailable or empty.');
            records(section(summary,sqlite?'Full text and virtual tables':pg?'Ownership, policies and publications':'Partitions',false),
                result.storage,'No matching objects visible.');
            samples(summary,result.special,request,run,signal);
            if (result.replicationEnabled) records(section(summary,'Server replication',false),result.replication,'No replication channels visible.');
            if (result.subscriptions.length) records(section(summary,'Subscriptions',false),result.subscriptions);
            if (!sqlite && !readonly) enginePlans(summary,pg,result,request,run,signal);
            if (sqlite && result.editable && !readonly && result.storage.length) {
                const special = section(summary,'Virtual table maintenance',false);
                const row = line(special);
                const selected = field(row,'Virtual table',result.storage.map(item=>item.name));
                const task = field(row,'Virtual operation',[['Check FTS5 index','ftsCheck'],['Optimize FTS5 segments','ftsOptimize'],['Check R-tree','treeCheck']]);
                const review = node(special,'div');
                row.oninput = ()=>review.replaceChildren();
                action(row,'Review virtual maintenance',()=>run(async()=>{
                    review.replaceChildren();
                    const args = {table:selected.value,task:task.value};
                    const plan = await request('maintainPreview',args);
                    if (signal.aborted || args.task!==task.value || args.table!==selected.value) return;
                    node(review,'pre',plan.sql);
                    hint(review,'Checks roll back. Optimization merges full-text segments in a transaction with integrity checks before and after.');
                    const verified = field(line(review),'Backup verified','checkbox');
                    const apply = action(line(review),'Run reviewed operation',()=>run(async()=>{
                        const result = await request('maintainApply',{...args,preview:plan.token});
                        review.replaceChildren();
                        records(review,result.messages);
                    },true),true);
                    apply.disabled = true;
                    verified.onchange = ()=>{ apply.disabled = !verified.checked; };
                }));
            }
            actions.hidden = !result.editable || readonly || !profile.tables.length;
            message(!actions.hidden?'Health refreshed':'Monitoring only · Maintenance requires a writable, enabled server profile');
        } finally { controls.inert = false; }
    }
    actions.hidden = true;
    const row = line(actions);
    const relation = field(row,'Table',profile.tables,table());
    const task = field(row,'Operation',sqlite || pg?[['Update statistics','analyze'],['Vacuum','vacuum'],['Rebuild indexes','reindex']]:[['Update statistics','analyze'],['Quick table check','check']]);
    hint(actions,'These operations may lock tables and use temporary disk space. Schedule a quiet period and verify your backup first.'+
        (sqlite?' VACUUM rewrites the entire file and can change implicit row IDs.':''));
    const preview = node(actions,'div');
    action(row,'Review maintenance',()=>run(async()=>{
        preview.replaceChildren();
        const args = {table:relation.value,task:task.value};
        const plan = await request('maintainPreview',args);
        if (signal.aborted || args.table!==relation.value || args.task!==task.value) return;
        node(preview,'pre',plan.sql);
        const confirm = field(line(preview),'Backup verified and space available','checkbox');
        const apply = action(line(preview),'Run maintenance',()=>run(async()=>{
            if (!confirm.checked) return;
            apply.disabled = true;
            message('Running maintenance…');
            const result = await request('maintainApply',{...args,preview:plan.token});
            preview.replaceChildren();
            if (result.messages.length) records(preview,result.messages);
            await load(false);
            message('Maintenance complete · Health refreshed');
        },true),true);
        apply.disabled = true;
        confirm.onchange = ()=>{ apply.disabled = !confirm.checked; };
    }));
    row.oninput = ()=>preview.replaceChildren();
    await load(false);
}
