import { copyText } from '../../../Shared/Scripts/clipboard.js';
import { node, line, field, action, hint, section, grid, options } from './workbench-controls.js';

function describe(column) {
    return [column.label,column.nullable?'NULL':'NOT NULL',column.default!=null?'default '+column.default:'',
        column.extra,column.collation,column.comment,column.key==='PRI'?'primary':''].filter(Boolean).join(' · ');
}

function indexText(index) {
    const columns = index.columns.map(c=>c.name+(c.prefix?'('+c.prefix+')':'')+(c.descending?' DESC':'')+(c.collation?' '+c.collation:''));
    return [index.unique?'unique':'',index.type,index.visibility,index.comment,index.constraint,index.simple===false?'special':'',columns.join(', ')].filter(Boolean).join(' · ');
}

function compareMetadata(source,target) {
    const entries = new Map();
    for (const [side,catalog] of [source,target].entries()) {
        for (const {kind,name,detail} of catalog.entries) {
            const key = JSON.stringify([kind,name]);
            if (!entries.has(key)) entries.set(key,{label:kind+' · '+name,sides:[[],[]]});
            entries.get(key).sides[side].push(detail);
        }
    }
    const rows = [];
    for (const {label,sides} of entries.values()) {
        const [a,b] = sides.map(values=>values.sort().join(' · '));
        const display = values=>values.map(value=>JSON.parse(value).map(v=>v ?? '—').join(' · ')).join(' / ');
        if (a!==b) rows.push([label,!a?'Target only':!b?'Source only':'Changed',display(sides[0]),display(sides[1])]);
    }
    for (const warning of new Set([...source.warnings,...target.warnings])) rows.push(['Coverage',warning]);
    return rows;
}

function columnType(column,types) {
    const label = column.label.toUpperCase();
    const canonical = label.replace(/^INTEGER$/,'INT').replace(/^CHARACTER VARYING/,'VARCHAR')
        .replace(/^NUMERIC\(/,'DECIMAL(').replace(/^TIMESTAMP WITHOUT TIME ZONE$/,'TIMESTAMP')
        .replace(/^TIMESTAMP WITH TIME ZONE$/,'TIMESTAMPTZ').replace(/^(INT|BIGINT)\(\d+\)$/,'$1');
    return types.find(type=>type===label) || types.find(type=>type===canonical);
}

// Never reuse a source DDL fragment. Translate only supported additions to typed schema operations.
function differences(source,target,sameEngine) {
    const rows = compareMetadata(source.metadata,target.metadata),changes = [];
    function compare(kind,items,other,describe,propose) {
        const from = new Map(items.map(item=>[item.name,item]));
        const to = new Map(other.map(item=>[item.name,item]));
        for (const key of new Set([...from.keys(),...to.keys()])) {
            const a = from.get(key), b = to.get(key);
            const left = a && describe(a), right = b && describe(b);
            if (left===right) continue;
            const change = !b && sameEngine && target.revision && propose?.(a);
            if (change) changes.push(change);
            rows.push([kind+' · '+key,!a?'Target only':b?'Changed':change?'Can add':'Source only',left,right]);
        }
    }
    compare('Column',source.columns,target.columns,describe,column=>{
        const type = columnType(column,target.columnTypes);
        if (!type || !column.nullable || column.generated || column.auto || column.extra || column.key==='PRI' ||
            (column.default!=null && column.default!=='NULL')) return;
        return {kind:'addColumn',name:column.name,type};
    });
    const names = new Set([...target.columns,...changes].map(c=>c.name));
    compare('Index',source.indexes,target.indexes,indexText,index=>{
        if (index.primary || index.name==='PRIMARY' || index.locked || index.constraint || index.simple===false || index.type.toUpperCase()!=='BTREE'
            || index.columns.some(c=>!names.has(c.name) || c.prefix || c.descending || (c.collation && c.collation!=='BINARY'))) return;
        return {kind:'addIndex',name:index.name,type:index.unique?'unique':'index',columns:index.columns.map(c=>c.name)};
    });
    const order = table=>table.columns.map(column=>column.name);
    if (JSON.stringify(order(source))!==JSON.stringify(order(target))) rows.push(['Column order','Changed',order(source).join(', '),order(target).join(', ')]);
    const references = table=>table.foreignKeys.map(key=>({...key,scope:key.schema===table.schema?'':key.schema+'.'}));
    compare('Reference',references(source),references(target),key=>key.scope+key.table+' · '+key.columns.map(pair=>pair.join(' → ')).join(', '));
    return {rows,changes};
}

function download(text) {
    const link = document.createElement('a');
    link.download = 'migration.sql';
    link.href = URL.createObjectURL(new Blob([text+'\n'],{type:'text/plain;charset=utf-8'}));
    link.click();
    setTimeout(()=>URL.revokeObjectURL(link.href),1000);
}

function script(parent,sql) {
    node(parent,'pre',sql).tabIndex = 0;
    const tools = line(parent);
    action(tools,'Copy SQL',()=>copyText(sql,'Migration copied.'));
    action(tools,'Download SQL',()=>download(sql));
    parent.scrollIntoView({block:'nearest'});
}

function portableTable(source,types) {
    const keys = source.indexes.find(index=>index.primary || index.name==='PRIMARY')?.columns.map(c=>c.name) || [];
    const columns = source.columns.map(column=>{
        const auto = !!column.auto || /auto_increment/i.test(column.extra);
        const type = columnType(column,types);
        if (!type || column.generated || /generated/i.test(column.extra) ||
            (!auto && column.default!=null && column.default!=='NULL')) return null;
        return {name:column.name,type,auto,primary:keys.includes(column.name),nullable:column.nullable};
    });
    if (columns.includes(null) || keys.join()!==columns.filter(c=>c.primary).map(c=>c.name).join()) {
        return null;
    }
    return JSON.stringify({table:source.table,create:true,columns});
}

async function missingTable(source,parent,request,message) {
    const definition = portableTable(source,(await request('designOptions')).types);
    if (!definition) return hint(parent,'Use the table designer for custom types, defaults, generated columns or primary key order.');
    const {sql} = await request('designPreview',{definition});
    hint(parent,'Base table only. Review defaults, collations, indexes, constraints and relationships separately.');
    script(parent,sql);
    message('Generated CREATE TABLE · No changes applied.');
}

export function compareSchemas({panel,profile,profiles,profileLabel,table,request,run,message,readonly,signal}) {
    hint(panel,'Choose a source to compare with the current connection. Generate SQL for the target without running it.');
    const controls = line(panel);
    const origin = field(controls,'Source connection',[...profiles.values()].map(item=>[profileLabel(item),item.id]),profile.id);
    const left = field(controls,'Source table',profile.tables,table());
    const right = field(controls,'Target table',profile.tables,profile.tables.find(name=>name!==left.value));
    const check = action(controls,'Compare tables',compare,true);
    const range = field(controls,'Source batch',[['All tables','0']]);
    range.parentElement.hidden = true;
    range.onchange = clear;
    const compareAll = action(controls,'Compare schemas',()=>run(whole));
    const inventory = node(panel,'div');
    const body = node(panel,'div');
    function clear() {
        body.replaceChildren();
        message();
        compareAll.disabled = !left.value || origin.value===profile.id;
        check.disabled = !left.value || (origin.value===profile.id && left.value===right.value);
        check.textContent = right.value?'Compare tables':'Inspect missing table';
    }
    function choose() {
        const missing = !profile.tables.includes(left.value);
        const choices = missing ? [['New table · '+left.value,''],...profile.tables] : profile.tables;
        options(right,choices,origin.value===profile.id?right.value:missing?'':left.value);
        clear();
    }
    function catalog(tables) {
        const source = new Set(tables), target = new Set(profile.tables);
        const names = [...new Set([...tables,...profile.tables])].sort();
        const delta = names.filter(key=>!source.has(key) || !target.has(key));
        const box = section(inventory,delta.length+' unmatched table names · '+(names.length-delta.length)+' shared',false);
        const batches = Array.from({length:Math.ceil(tables.length/500)},(_,i)=>[
            (i*500+1)+'–'+Math.min((i+1)*500,tables.length)+' of '+tables.length,String(i)]);
        options(range,batches,'0');
        range.parentElement.hidden = batches.length<=1;
        const pages = line(box);
        const output = node(box,'div');
        let current = 0;
        const draw = page=>{
            current = page;
            output.replaceChildren();
            grid(output,['Table','Location'],delta.slice(page*100,page*100+100).map(key=>[key,source.has(key)?'Source only':'Target only']),'Table names match.');
            back.disabled = page===0;
            more.disabled = (page+1)*100>=delta.length;
            label.textContent = 'Page '+(current+1)+' of '+Math.ceil(delta.length/100);
        };
        const back = action(pages,'Previous names',()=>draw(current-1));
        const label = hint(pages,'');
        const more = action(pages,'Next names',()=>draw(current+1));
        pages.hidden = delta.length<=100;
        draw(0);
    }
    catalog(profile.tables);
    clear();
    left.onchange = choose;
    right.onchange = clear;
    origin.onchange = () => run(async()=>{
        inventory.replaceChildren();
        options(left,[]);
        clear();
        message('Reading source tables…');
        origin.disabled = true;
        try {
            const {tables} = await request('tables',{},origin.value);
            options(left,tables,right.value);
            catalog(tables);
            choose();
            if (!tables.length) message('No source tables available.');
        } finally { origin.disabled=false; }
    });
    // Keep one catalog request in flight per connection. A byte or time limit can
    // shorten the prefix returned by the server. Never skip over an unread table.
    async function* definitions(names,connection) {
        let bytes = 0;
        for (let i=0; i<names.length;) {
            signal.throwIfAborted();
            const chunk = names.slice(i,i+25);
            const result = await request('compareMetadata',{tables:JSON.stringify(chunk)},connection);
            signal.throwIfAborted();
            if (!Array.isArray(result.definitions) || !result.definitions.length || result.definitions.length>chunk.length
                || result.definitions.some((definition,index)=>definition.table!==chunk[index])
                || !Number.isSafeInteger(result.bytes) || result.bytes<=0) {
                throw new Error('Incomplete comparison response. Refresh the catalog and try again.');
            }
            bytes += result.bytes;
            if (bytes>32*1024*1024) throw new Error('Definitions exceed 32 MiB. Use Compare tables for this catalog.');
            for (const definition of result.definitions) yield [names[i++],definition];
        }
    }
    async function whole() {
        clear();
        const all = new Set([...left.options].map(o=>o.value));
        const start = Number(range.value)*500;
        const names = [...all].slice(start,start+500);
        if (all.size>500) hint(body,'Showing source tables '+(start+1)+'–'+(start+names.length)+' of '+all.size+'. Review dependencies across batches before assembling scripts.');
        controls.inert = true;
        const source = new Map();
        const same = profiles.get(origin.value).driver===profile.driver;
        const generate = same && !readonly && all.size<=500;
        if (all.size>500) hint(body,'Use Compare tables to plan additions individually when the catalog spans batches.');
        const commands = [], notices = [];
        const order = [], visiting = new Set(), seen = new Set();
        function visit(name) {
            if (seen.has(name)) return;
            if (visiting.has(name)) { notices.push('Cycle involving '+name+' · Review references manually.'); return; }
            visiting.add(name);
            for (const fk of source.get(name).foreignKeys) if (source.has(fk.table)) visit(fk.table);
            visiting.delete(name);
            seen.add(name);
            order.push(name);
        }
        try {
            const [aScope,bScope] = await Promise.all([origin.value,profile.id].map(id=>request('compareMetadata',{},id)));
            const settings = compareMetadata(aScope.metadata,bScope.metadata);
            grid(section(body,'Database options and permissions'),['Object','Status','Source','Target'],settings,'Visible database options and grants match.');
            hint(body,'Only catalog-visible grants are compared. Inherited rights, external roles and policies can change effective access. Textual definitions can differ by schema name.');
            const types = generate?(await request('designOptions')).types:[];
            message('Reading source definitions…');
            for await (const [name,definition] of definitions(names,origin.value)) {
                source.set(name,definition);
                message('Reading source definitions · '+source.size+' of '+names.length);
            }
            names.forEach(visit);
            async function inventoryFor(connection) {
                const all = {views:[],objects:[],truncated:false};
                for (let page=0;page<20;page++) {
                    const chunk = await request('inventory',{inventoryPage:page},connection);
                    all.views.push(...chunk.views);
                    all.objects.push(...chunk.objects);
                    all.truncated = chunk.truncated;
                    if (!chunk.truncated || signal.aborted) break;
                }
                return all;
            }
            const [from,to] = await Promise.all([origin.value,profile.id].map(inventoryFor));
            const fingerprints = inventory=>new Map([...inventory.views,...inventory.objects].map(item=>[item.kind+' · '+item.name,item.fingerprint]));
            const a = fingerprints(from), b = fingerprints(to);
            const extra = [...new Set([...a.keys(),...b.keys()])].map(item=>[item,!a.has(item)?'Target only':!b.has(item)?'Source only':
                !same || !a.get(item) || !b.get(item)?'Definition unavailable or incompatible':a.get(item)===b.get(item)?'Matching body':'Different body']);
            if (extra.length) {
                const objects = section(body,'Other objects · '+extra.length,false);
                hint(objects,'Compares complete visible body fingerprints. Review execution settings and any privileges outside the visible catalogs separately.');
                grid(objects,['Object','Status'],extra);
            }
            if (from.truncated || to.truncated) notices.push('Object inventory truncated. Check names in the native catalog.');
            const present = new Set(profile.tables);
            const targets = definitions(order.filter(name=>present.has(name)),profile.id);
            let changed = 0;
            for (const name of order) {
                if (signal.aborted) return;
                message('Comparing '+name+'…');
                const original = source.get(name);
                if (!present.has(name)) {
                    changed++;
                    const definition = generate && portableTable(original,types);
                    if (definition) commands.push((await request('designPreview',{definition})).sql);
                    notices.push(name+(definition?' · Base table only. Review indexes, defaults and constraints.':' · Missing table needs manual design.'));
                    continue;
                }
                const {value:pair} = await targets.next();
                if (pair?.[0]!==name) throw new Error('Target tables changed. Refresh and compare again.');
                const current = pair[1];
                const {rows,changes} = differences(original,current,same);
                if (!rows.length) continue;
                changed++;
                grid(section(body,name+' · '+rows.length+' changes',false),['Object','Status','Source','Target'],rows);
                if (generate && changes.length && changes.length<=32) {
                    const plan = await request('schemaPreview',{table:name,revision:current.revision,changes:JSON.stringify(changes)});
                    commands.push(plan.sql);
                }
                if (rows.length!==changes.length || changes.length>32) notices.push(name+' · Review unsupported differences manually.');
            }
            const retained = profile.tables.filter(name=>!all.has(name));
            for (const name of retained.slice(0,500)) notices.push(name+' · Target only. Retained.');
            if (retained.length>500) notices.push('See unmatched table names for all '+retained.length+' target-only tables.');
            hint(body,'Parent tables first. Additions only. Review dependencies, collations, indexes, generated values and all non-table objects. Recompare after testing on an isolated target.');
            if (notices.length) grid(body,['Review required'],notices.map(text=>[text]));
            if (commands.length) script(body,commands.join('\n\n'));
            message(changed+' changed or missing tables · '+commands.length+' SQL plans · Nothing applied');
        } finally { controls.inert = false; }
    }
    function compare() {
        void run(async()=>{
            clear();
            controls.inert = true;
            message('Comparing definitions…');
            try {
                const source = await request('compareMetadata',{table:left.value},origin.value);
                const compatible = profiles.get(origin.value).driver===profile.driver;
                if (!right.value) {
                    node(section(body,'Source definition'),'pre',source.ddl || 'Definition unavailable.');
                    message('Source only · '+source.table);
                    if (!readonly && compatible) await missingTable(source,body,request,message);
                    else hint(body,'Generating a base table requires a writable project and matching engines.');
                    return;
                }
                const target = await request('compareMetadata',{table:right.value});
                if (signal.aborted) return;
                const {rows,changes} = differences(source,target,compatible);
                message(rows.length+' differences · '+changes.length+' candidate additions');
                grid(body,['Object','Status','Source','Target'],rows,'Compared table metadata matches.');
                hint(body,'Only visible direct grants are compared. Check effective permissions and review full definitions for engine-specific expressions. Changes and removals require manual review.');
                const definitions = section(body,'Source and target definitions',false);
                const pair = node(definitions,'div','','dbComparison');
                for (const [label,item] of [['Source',source],['Target',target]]) {
                    const part = node(pair,'section');
                    node(part,'h4',label+' · '+item.table);
                    node(part,'pre',item.ddl || 'Definition unavailable.').tabIndex = 0;
                }
                if (!compatible) return hint(body,'Cross-engine comparisons are informational. Generate migrations between matching engines.');
                if (!changes.length || readonly) return;
                const box = section(body,'Migration to '+profileLabel(profile)+' · '+target.table);
                hint(box,'Choose up to 32 additions. Check indexes and dependencies before running the script. Unique indexes require distinct existing values.');
                const choices = changes.map((change,index)=>{
                    const label = node(box,'label','','compactToolbar');
                    const input = node(label,'input');
                    input.type = 'checkbox';
                    input.checked = index<32;
                    label.append(change.kind==='addColumn'?'Add '+change.name+' · '+change.type:'Add '+change.type+' index '+change.name+' ('+change.columns.join(', ')+')');
                    return input;
                });
                const buttons = line(box);
                const output = node(box,'div');
                const generate = action(buttons,'Generate migration',()=>run(async()=>{
                    const selected = changes.filter((_,i)=>choices[i].checked);
                    output.replaceChildren();
                    if (!selected.length || selected.length>32) return message('Choose 1–32 additions.',true);
                    message('Validating the target…');
                    box.inert = true;
                    try {
                        const {sql} = await request('schemaPreview',{table:target.table,revision:target.revision,changes:JSON.stringify(selected)});
                        script(output,sql);
                        message('Generated for '+target.table+' · No changes applied.');
                    } finally { box.inert = false; }
                }),true);
                box.oninput = ()=>{ output.replaceChildren(); generate.disabled = !choices.some(c=>c.checked); message(); };
            } finally { controls.inert = false; }
        });
    }
}
