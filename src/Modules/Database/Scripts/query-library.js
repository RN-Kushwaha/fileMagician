import { node, line, field, action, hint, section, grid } from './workbench-controls.js';
import { notify } from '../../../Shared/Scripts/api.js';

import { download, downloadParts } from './database-tools.js';

const charts = [['Bars','bar'],['Line','line'],['Data table','table']];
const sorts = [['Query order','original'],['Highest first','desc'],['Lowest first','asc'],['Label','name']];
const calculations = [['Row count','count'],['Sum','sum'],['Average','avg'],['Minimum','min'],['Maximum','max']];
const label = value => value===null?'NULL':value===''?'Empty string':String(value);
const format = new Intl.NumberFormat(undefined,{maximumSignificantDigits:10});

function groupRows(result,group,measure,aggregate) {
    const categories = new Map();
    let skipped = 0;
    for (const row of result.rows) {
        const key = row[group];
        const raw = row[measure];
        const value = aggregate==='count'?1:Number(raw);
        if (aggregate!=='count' && (raw==null || !String(raw).trim() || !Number.isFinite(value) || Math.abs(value)>Number.MAX_SAFE_INTEGER)) {
            skipped++;
            continue;
        }
        if (!categories.has(key)) categories.set(key,{key,value,rows:[]});
        const current = categories.get(key);
        if (current.rows.length) {
            if (aggregate==='min') current.value = Math.min(current.value,value);
            else if (aggregate==='max') current.value = Math.max(current.value,value);
            else current.value += value;
        }
        current.rows.push(row);
    }
    const groups = [...categories.values()];
    if (aggregate==='avg') for (const item of groups) item.value /= item.rows.length;
    return {groups,skipped};
}

function plot(parent,groups,type,select) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
    svg.setAttribute('viewBox','0 0 620 204');
    svg.setAttribute('width','100%');
    svg.setAttribute('aria-hidden','true');
    parent.append(svg);
    function draw(tag,attributes) {
        const el = document.createElementNS(svg.namespaceURI,tag);
        for (const [key,value] of Object.entries(attributes)) el.setAttribute(key,value);
        svg.append(el);
        return el;
    }
    const values = groups.map(g=>g.value);
    const max = Math.max(0,...values), min = Math.min(0,...values);
    const step = 552/groups.length;
    const x = i=>60+step*(i+.5);
    const y = value=>12+(max-value)*155/(max-min||1);
    for (const tick of new Set([min,0,max])) {
        draw('line',{x1:59,x2:615,y1:y(tick),y2:y(tick),stroke:'var(--line)'});
        draw('text',{x:54,y:y(tick)+4,'text-anchor':'end',fill:'var(--muted)','font-size':12}).textContent =
            new Intl.NumberFormat(undefined,{notation:'compact',maximumFractionDigits:1}).format(tick);
    }
    if (type==='line') draw('polyline',{points:values.map((v,i)=>x(i)+','+y(v)).join(' '),stroke:'var(--accent)','stroke-width':2,fill:'none'});
    groups.forEach(({key,value},i)=>{
        const width = Math.min(66,step*.7);
        const point = type==='line'?draw('circle',{cx:x(i),cy:y(value),r:5}):
            draw('rect',{x:x(i)-width/2,y:Math.min(y(value),y(0)),width,height:Math.max(2,Math.abs(y(value)-y(0))),rx:3});
        point.setAttribute('fill','var(--accent)');
        point.style.cursor = 'pointer';
        point.onclick = ()=>select(i);
        nodeTitle(point,label(key)+' · '+format.format(value));
        if (i%Math.ceil(groups.length/7)===0) {
            const name = label(key);
            draw('text',{x:x(i),y:190,'text-anchor':'middle',fill:'var(--ink)','font-size':12}).textContent =
                name.length>9?name.slice(0,8)+'…':name;
        }
    });
    function nodeTitle(parent,text) {
        const title = document.createElementNS(svg.namespaceURI,'title');
        title.textContent = text;
        parent.append(title);
    }
}

async function visualize(box,result,item,context) {
    if (!result.rows.length) return hint(box,'The query returned no rows.');
    if (result.previewOnly) return hint(box,'Exclude binary or oversized columns to chart this query.');
    const names = result.columns.map(column=>column.name);
    const controls = line(box);
    const type = field(controls,'Chart',charts,item.chart);
    const category = field(controls,'Group by',names,item.group || names.find((_,i)=>result.rows.some(row=>row[i]!=null && !Number.isFinite(+row[i]))));
    const aggregate = field(controls,'Calculation',calculations,item.aggregate || (result.aggregate?'sum':'count'));
    const measure = field(controls,'Measure',names,item.measure || names.find((_,i)=>result.rows.some(row=>row[i]!=null && Number.isFinite(+row[i]))));
    const order = field(controls,'Sort groups',sorts,item.sort);
    const scope = field(controls,'Calculate over',[['All query pages','all'],['Current page','page']],item.id?'all':'page');
    const body = node(box,'div');
    const tools = line(box);
    const config = ()=>({chart:type.value,sort:order.value,group:category.value,aggregate:aggregate.value,measure:measure.value});
    action(tools,'Open SQL',()=>context.open(item.sql));
    if (!context.readonly) action(tools,item.id?'Edit chart & query':'Save to dashboard',()=>
        context.view('save',{...item,...config(),dashboard:item.dashboard || 'Overview'}),true);
    let version = 0;
    async function render(page=0) {
        const current = ++version;
        body.replaceChildren();
        const table = type.value==='table';
        for (const input of [category,aggregate,order]) input.parentElement.hidden = table;
        measure.parentElement.hidden = table || aggregate.value==='count';
        scope.parentElement.hidden = table;
        order.options[0].disabled = scope.value==='all';
        if (scope.value==='all' && !table) {
            if (order.value==='original') order.value = 'name';
            hint(body,'Calculating all query pages…');
            try {
                const report = await context.request('query',{sql:item.sql,parameters:item.parameters || '{}',seconds:item.seconds || '',
                    group:category.value,calculation:aggregate.value,measure:measure.value,sort:order.value,queryPage:page});
                if (current!==version || context.signal.aborted) return;
                body.replaceChildren();
                if (report.previewOnly) return hint(body,'Use shorter, nonbinary grouping values.');
                hint(body,'All query pages · '+(report.hasMore || page?'Group page '+(page+1):'All groups')+
                    (item.filtered?' · Local result filter excluded':''));
                const groups = report.rows.map(([key,raw,count])=>({key,raw,count,value:Number(raw)}));
                const valid = groups.filter(g=>g.raw!==null && Number.isFinite(g.value));
                if (valid.length!==groups.length) hint(body,'Groups with NULL or nonnumeric results appear only in the table.');
                let position = 0;
                const chart = node(body,'div');
                const showGroups = ()=>{
                    chart.replaceChildren();
                    const slice = valid.slice(position,position+12);
                    const detail = hint(chart,'');
                    const select = i=>{ detail.textContent = label(slice[i].key)+' · '+slice[i].raw+' · '+slice[i].count+' source rows'; };
                    if (slice.length) plot(chart,slice,type.value,select);
                    const buttons = line(chart);
                    if (page || position) action(buttons,'Previous groups',()=>{
                        if (!position) return render(page-1);
                        position-=12;
                        showGroups();
                    });
                    if (report.hasMore || position+12<valid.length) action(buttons,'Next groups',()=>{
                        if (position+12>=valid.length) return render(page+1);
                        position+=12;
                        showGroups();
                    });
                    slice.forEach((g,i)=>action(buttons,label(g.key)+' · '+format.format(g.value),()=>select(i)));
                };
                showGroups();
                grid(section(body,'Exact database values · '+groups.length,false),report.columns.map(c=>c.name),report.rows);
            } catch (error) {
                if (current===version) body.replaceChildren(error.message);
            }
            return;
        }
        hint(body,result.rows.length+' rows'+(result.aggregate
            ? (result.hasMore?' · Database aggregates · More groups available':' · Database aggregates')
            : ' · Preview · Calculations cover returned rows only.')+
            (item.filtered?' · Filtered rows only. Saving uses the full query.':''));
        if (table) return grid(body,names,result.rows);
        const {groups,skipped} = groupRows(result,category.selectedIndex,measure.selectedIndex,aggregate.value);
        if (skipped) hint(body,skipped+' missing, nonnumeric or out-of-range values excluded.');
        if (!groups.length) return hint(body,'Choose a numeric measure or use row count.');
        if (order.value==='name') groups.sort((a,b)=>label(a.key).localeCompare(label(b.key)));
        if (['desc','asc'].includes(order.value)) groups.sort((a,b)=>(a.value-b.value)*(order.value==='desc'?-1:1));
        let start = 0;
        const chartPage = node(body,'div');
        const show = () => {
            chartPage.replaceChildren();
            const slice = groups.slice(start,start+12);
            plot(chartPage,slice,type.value,i=>buttons[i].click());
            const navigation = line(chartPage);
            if (groups.length>12) {
                action(navigation,'Previous',()=>{ start-=12; show(); }).disabled = start===0;
                hint(navigation,(start+1)+'–'+(start+slice.length)+' of '+groups.length);
                action(navigation,'Next',()=>{ start+=12; show(); }).disabled = start+12>=groups.length;
            }
            const detail = node(chartPage,'div');
            const buttons = slice.map(({key,value,rows})=>{
                const button = action(navigation,label(key)+' · '+format.format(value),()=>{
                    for (const sibling of buttons) sibling.setAttribute('aria-pressed',String(button===sibling));
                    detail.replaceChildren();
                    hint(detail,category.value+' · '+label(key)+' · '+rows.length+' contributing rows');
                    grid(detail,names,rows);
                });
                button.setAttribute('aria-pressed','false');
                return button;
            });
        };
        show();
    }
    controls.onchange = ()=>render();
    if ((item.group && !names.includes(item.group)) || (item.aggregate!=='count' && item.measure && !names.includes(item.measure))) {
        hint(body,'A saved column is missing. Choose a new grouping or measure.');
    } else await render();
}

export function chart(context) {
    if (!context.entry.exporting) node(context.panel,'h3','Chart query result');
    const {panel,entry,request,signal,profile,run,message} = context;
    const exports = section(panel,'Export all query pages',!!entry.exporting);
    hint(exports,'Run again from the SQL offset. LIMIT sets page size. Local result filters are excluded. Up to 20 million rows or 4 GiB.');
    const tools = line(exports);
    const format = field(tools,'Export as',[['Spreadsheet-safe CSV','csv'],['JSON Lines','jsonl']]);
    const prepared = line(exports);
    let ready;
    function release() {
        if (ready) context.query('cancelTransfer',{transfer:ready,connection:profile.id}).catch(()=>{ /* Expiry also cleans up abandoned downloads. */ });
        ready = undefined;
        prepared.replaceChildren();
    }
    signal.addEventListener('abort',release,{once:true});
    const prepare = action(tools,'Prepare file',()=>run(async()=>{
        tools.inert = true;
        release();
        const runId = Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('');
        message('Preparing all pages…');
        action(prepared,'Cancel export',()=>run(async()=>message((await request('cancelQuery',{runId})).message)));
        try {
            const data = await request('exportData',{sql:entry.sql,parameters:entry.parameters || '{}',seconds:entry.seconds || '',format:format.value,runId});
            if (signal.aborted) return;
            prepared.replaceChildren();
            ready = data.transfer;
            downloadParts(prepared,profile.id,data);
            message(data.count.toLocaleString()+' rows ready');
            action(prepared,'Download '+data.format.toUpperCase(),()=>{
                ready = undefined;
                download(profile.id,data.transfer);
                prepared.replaceChildren();
                message('Download requested.');
            },true).focus();
        } catch (error) { prepared.replaceChildren(); throw error; }
        finally { tools.inert = false; }
    }));
    format.onchange = ()=>{ release(); prepare.focus(); };
    if (!entry.exporting) visualize(panel,entry.result,entry,context);
}

function parameterNames(sql) {
    const unquoted = sql.replace(/'(?:''|[^'])*'|"(?:""|[^"])*"|\x60(?:\x60\x60|[^\x60])*\x60/g,'');
    return [...new Set([...unquoted.matchAll(/:([a-zA-Z_][a-zA-Z_0-9]*)/g)].map(match=>match[1]))];
}

export function save({profile,panel,entry={},view,request,run,message,readonly}) {
    if (readonly) return;
    node(panel,'h3',entry.id?'Edit saved query':'Save query');
    const fields = line(panel);
    const name = field(fields,'Query name','text',entry.name || '');
    name.maxLength = 100;
    const board = field(fields,'Dashboard (optional)','text',entry.dashboard || '');
    board.maxLength = 80;
    const editor = line(panel);
    const sql = field(editor,'SQL','textarea',entry.sql || '');
    sql.rows = 6;
    sql.maxLength = 8192;
    sql.parentElement.style.width = '100%';
    const schedule = profile.reports && field(line(panel),'Background schedule',[['Off','0'],['Every 15 minutes','15'],['Hourly','60'],['Every 6 hours','360'],['Daily','1440']],String(entry.minutes || 0));
    const parameters = line(panel);
    const inputs = new Map();
    if (schedule) {
        hint(panel,'The report worker stores schedule values and the latest 25-row preview encrypted. Anyone with library access can see them. Avoid secrets. Live dashboard filters stay separate.');
        schedule.onchange = sql.oninput = ()=>{
            const names = schedule.value==='0' ? [] : parameterNames(sql.value);
            for (const [name,input] of inputs) {
                if (names.includes(name)) continue;
                input.parentElement.remove();
                inputs.delete(name);
            }
            for (const name of names) if (!inputs.has(name)) {
                const value = Object.hasOwn(entry.scheduleParameters || {},name) ? entry.scheduleParameters[name] : '';
                inputs.set(name,field(parameters,'Schedule :'+name,'text',value));
            }
            parameters.hidden = !names.length;
        };
        schedule.onchange();
    }
    const settings = line(panel);
    const type = field(settings,'Chart',charts,entry.chart);
    const order = field(settings,'Sort groups',sorts,entry.sort);
    const group = field(settings,'Group column','text',entry.group || '');
    const aggregate = field(settings,'Calculation',calculations,entry.aggregate);
    const measure = field(settings,'Measure column','text',entry.measure || '');
    const update = ()=>{
        settings.hidden = !board.value.trim();
        order.parentElement.hidden = group.parentElement.hidden = aggregate.parentElement.hidden = type.value==='table';
        measure.parentElement.hidden = type.value==='table' || aggregate.value==='count';
    };
    board.oninput = type.onchange = aggregate.onchange = update;
    update();
    hint(panel,'Saved for this workspace and connection. Leave Dashboard blank for a draft. Dashboard cards require one supported SELECT. Avoid secrets in SQL.');
    const actions = line(panel);
    action(actions,entry.id?'Update query':'Save query',async()=>{
        let saved;
        await run(async()=>{
            message('Saving…');
            const args = {name:name.value.trim(),sql:sql.value,dashboard:board.value.trim(),group:group.value.trim(),
                chart:type.value,sort:order.value,aggregate:aggregate.value,measure:measure.value.trim()};
            if (schedule) args.minutes = schedule.value;
            if (inputs.size) args.scheduleParameters = JSON.stringify(Object.fromEntries([...inputs].map(([key,input])=>[key,input.value])));
            if (entry.id) Object.assign(args,{id:entry.id,revision:entry.revision});
            saved = (await request('saveQuery',args)).entry;
        },true);
        if (saved) {
            view('library');
            notify('Query saved.');
        }
    },true);
    action(actions,'Cancel',()=>view('library'));
    name.focus();
}

export async function library({panel,view,request,run,message,readonly,open,signal}) {
    const tools = line(panel);
    const search = field(tools,'Find saved queries','search');
    if (!readonly) action(tools,'New query',()=>view('save'));
    const list = node(panel,'div');
    message('Loading saved queries…');
    const {entries} = await request('library');
    if (signal.aborted) return;
    entries.sort((a,b)=>b.updated-a.updated);
    function render() {
        list.replaceChildren();
        const matches = entries.filter(item=>[item.name,item.sql,item.dashboard].join(' ').toLowerCase().includes(search.value.toLowerCase()));
        message(matches.length+' of '+entries.length+' saved queries');
        if (!matches.length) hint(list,entries.length?'No matches.':'Use Save query in the SQL editor to keep a draft or pin a chart.');
        for (const entry of matches) {
            const card = section(list,entry.name+(entry.dashboard?' · '+entry.dashboard:''),matches.length===1);
            hint(card,'Updated '+new Date(entry.updated*1000).toLocaleString());
            if (entry.minutes) {
                const report = section(card,'Scheduled every '+entry.minutes+' minutes',false);
                const last = entry.lastRun;
                if (!last) hint(report,'Waiting for the server report worker.');
                else {
                    hint(report,'Last run · '+new Date(last.at*1000).toLocaleString());
                    if (!last.ok) hint(report,'Run failed. Check permissions, SQL and the 64 KiB preview limit.');
                    else {
                        grid(report,last.columns,last.rows);
                        if (last.more || last.preview) hint(report,'Limited preview. Run the dashboard to explore all groups.');
                    }
                }
            }
            node(card,'pre',entry.sql).tabIndex = 0;
            const controls = line(card);
            action(controls,'Open in editor',()=>open(entry.sql),true);
            if (entry.dashboard) action(controls,'View dashboard',()=>view('dashboard',entry));
            if (readonly) continue;
            action(controls,'Edit',()=>view('save',entry));
            action(controls,'Duplicate',()=>view('save',{...entry,id:null,minutes:0,name:entry.name+' copy'}));
            const confirm = line(card);
            confirm.hidden = true;
            action(controls,'Delete',()=>{ confirm.hidden = false; });
            hint(confirm,'Delete this saved query and its dashboard card?');
            action(confirm,'Confirm delete',async()=>{
                let removed;
                await run(async()=>{ removed = await request('deleteQuery',{id:entry.id,revision:entry.revision}); },true);
                if (removed) view('library');
            });
            action(confirm,'Cancel',()=>{ confirm.hidden = true; });
        }
    }
    search.oninput = render;
    render();
}

export async function dashboard(context) {
    const {panel,request,message,entry,signal,view,readonly} = context;
    message('Finding dashboards…');
    const {entries} = await request('library');
    if (signal.aborted) return;
    const boards = [...new Set(entries.map(item=>item.dashboard).filter(Boolean))].sort();
    message();
    if (!boards.length) {
        hint(panel,'Save a SELECT with a dashboard name or use Chart on a query result to create your first dashboard.');
        if (!readonly) action(line(panel),'Add query',()=>view('save',{dashboard:'Overview'}));
        return;
    }
    const controls = line(panel);
    const board = field(controls,'Dashboard',boards,entry?.dashboard);
    const refresh = action(controls,'Refresh cards',load,true);
    const previous = action(controls,'Previous',()=>{ start-=6; load(); });
    const next = action(controls,'Next',()=>{ start+=6; load(); });
    const interval = field(controls,'Auto refresh',[['Off','0'],['Every minute','60'],['Every 5 minutes','300'],['Every 15 minutes','900']]);
    const filters = line(panel);
    let timer, inputs = [], running = false;
    function schedule() {
        clearTimeout(timer);
        if (!signal.aborted && !document.hidden && !running && +interval.value) timer = setTimeout(load,+interval.value*1000);
    }
    interval.onchange = schedule;
    signal.addEventListener('abort',()=>clearTimeout(timer),{once:true});
    document.addEventListener('visibilitychange',schedule,{signal});
    const cards = node(panel,'div');
    let start = 0;
    board.onchange = configure;
    async function configure() {
        start = 0;
        interval.value = '0';
        schedule();
        cards.replaceChildren();
        filters.replaceChildren();
        const names = new Set();
        for (const item of entries.filter(item=>item.dashboard===board.value)) {
            for (const name of parameterNames(item.sql)) names.add(name);
        }
        inputs = [...names].map(name=>[name,field(filters,':'+name,'text')]);
        if (inputs.length) {
            next.disabled = previous.disabled = true;
            return message('Enter shared parameter values and refresh cards. Values stay in this dialog.');
        }
        await load();
    }
    async function load() {
        if (running || signal.aborted) return;
        running = filters.inert = true;
        clearTimeout(timer);
        const parameters = JSON.stringify(Object.fromEntries(inputs.map(([key,input])=>[key,input.value])));
        const items = entries.filter(item=>item.dashboard===board.value);
        const page = items.slice(start,start+6);
        cards.replaceChildren();
        board.disabled = refresh.disabled = previous.disabled = next.disabled = true;
        for (const [i,item] of page.entries()) {
            if (signal.aborted) return;
            message('Running card '+(i+1)+' of '+page.length+'…');
            const box = section(cards,item.name);
            const status = hint(box,'Running SELECT…');
            try {
                const result = await request('query',{sql:item.sql,parameters});
                if (signal.aborted) return;
                status.remove();
                await visualize(box,result,{...item,parameters},context);
            } catch (error) {
                status.textContent = error.message;
                action(line(box),'Open SQL',()=>context.open(item.sql));
            }
        }
        running = filters.inert = board.disabled = refresh.disabled = false;
        schedule();
        previous.disabled = start===0;
        next.disabled = start+page.length>=items.length;
        message('Cards '+(start+1)+'–'+(start+page.length)+' of '+items.length+' · '+new Date().toLocaleTimeString());
    }
    await configure();
}
