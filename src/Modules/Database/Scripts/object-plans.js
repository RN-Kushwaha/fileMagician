import { partitionFields, constraintFields } from './engine-plans.js';
import { action, field, hint, line, node, section } from './workbench-controls.js';
import { copyText } from '../../../Shared/Scripts/clipboard.js';

export async function plans({view,profile,panel,table,request,run,readonly,signal,message,reload}) {
    if (readonly) return hint(panel,'Object changes require a writable project.');
    if (!profile.tables.length) return hint(panel,'Create a base table to plan changes.');
    const pg = profile.driver==='pgsql', sqlite = profile.driver==='sqlite';
    const controls = line(panel);
    const from = field(controls,'Source table',profile.tables,table());
    const kinds = [['Create view','view'],['Copy data to new table','copy'],['Rename table','rename'],['Change column','column'],
        ['Create trigger','trigger'],['Remove view','dropView'],['Remove trigger','dropTrigger']];
    if (!sqlite) kinds.push(['Create procedure','procedure'],['Remove procedure','dropProcedure']);
    if (!sqlite) kinds.push(['Create row count procedure','routine']);
    if (pg) kinds.push(['Publish table changes','publication']);
    if (!sqlite && !pg) kinds.push(['Manage partitions','partition']);
    if (profile.maria) kinds.push(['MariaDB system period','temporal']);
    if (sqlite) kinds.push(['Rewrite table constraint','constraint']);
    const kind = field(controls,'Operation',kinds);
    const form = node(panel,'div'), output = node(panel,'div');
    const mark = sqlite || pg?'"':String.fromCharCode(96);
    const q = name=>mark+name.replaceAll(mark,mark+mark)+mark;
    const prefix = q(sqlite?'main':profile.namespace || profile.schema)+'.';
    const clear = ()=>{ output.replaceChildren(); message(); };
    form.oninput = clear;
    function template(task,table,target,event,timing,body) {
        if (!target || !body.trim()) throw new Error('Enter an object name and a body.');
        const code = body.trim().replace(/;$/,'')+';';
        const dest = prefix+q(target);
        if (task==='trigger') return 'CREATE TRIGGER '+(pg?q(target):dest)+' '+timing+' '+event+' ON '+(sqlite?q(table):prefix+q(table))+
            ' FOR EACH ROW\n'+(pg?'EXECUTE FUNCTION '+prefix+q(body.trim())+'();':'BEGIN\n'+code+'\nEND;');
        if (pg && code.includes('$fm$')) throw new Error('Choose a different dollar quote in the body.');
        return 'CREATE PROCEDURE '+dest+'()'+(pg?' LANGUAGE plpgsql SECURITY INVOKER AS $fm$\nBEGIN\n'+code+'\nEND;\n$fm$;':' SQL SECURITY INVOKER\nBEGIN\n'+code+'\nEND;');
    }
    async function configure() {
        clear();
        form.replaceChildren();
        const task = kind.value, table = from.value;
        controls.inert = true;
        message('Checking table definition…');
        let source;
        try { source = await request('structure',{table}); }
        finally { controls.inert = false; }
        if (signal.aborted) return;
        message('Review a plan before making changes.');
        const box = line(form);
        const column = task==='column';
        const label = {column:'Column',constraint:'Constraint name',temporal:'Period start column'}[task] || 'Object name';
        const name = field(box,label,column?source.columns.map(c=>c.name):'text',column?undefined:task.startsWith('drop')?'':table+'_'+task);
        let args = ()=>({});
        const custom = ['trigger','procedure'].includes(task);
        if (task==='partition') {
            name.value = table;
            name.parentElement.hidden = true;
            args = partitionFields(box,source);
        } else if (task==='temporal') {
            name.value = 'version_start';
            const end = field(box,'Period end column','text','version_end');
            const type = field(box,'Period type',[['UTC timestamp','timestamp'],['Transaction ID','transaction']]);
            args = ()=>({end:end.value,periodType:type.value});
        } else if (task==='constraint') {
            args = constraintFields(form,source,profile.tables);
        } else if (column) {
            const current = hint(form,'');
            const types = line(form);
            const type = field(types,'Type and precision','text');
            const nullable = field(types,'Allow NULL','checkbox');
            const mode = field(types,'Default',[['Remove default','none'],['Literal value','literal'],['Current timestamp','now']]);
            const value = field(types,'Default value','text');
            const rule = sqlite && field(types,'Additional constraint',[['None',''],['Unique','unique'],['Nonnegative','nonnegative'],['Nonempty text','nonempty'],['Boolean (0 or 1)','boolean']]);
            const conversion = sqlite && field(types,'Conversion',[['Preserve stored values',''],['Exact integer ↔ text','exact']]);
            const copy = sqlite && field(line(form),'New SQLite copy path','text');
            if (copy) copy.placeholder = 'rebuilt.sqlite';
            function reset() {
                const c = source.columns.find(item=>item.name===name.value);
                type.value = c.label;
                if (rule) rule.value = '';
                if (conversion) conversion.value = '';
                nullable.checked = c.nullable;
                mode.value = 'none';
                value.value = '';
                value.parentElement.hidden = true;
                current.textContent = 'Current · '+c.label+' · '+(c.nullable?'Nullable':'Required')+' · Default '+(c.default ?? 'none')+
                    ' · '+source.indexes.filter(i=>i.columns.some(col=>col.name===c.name)).length+' related indexes';
            }
            name.onchange = reset;
            mode.onchange = ()=>{ value.parentElement.hidden = mode.value!=='literal'; };
            reset();
            args = ()=>({conversion:conversion?conversion.value:'',constraint:rule?rule.value:'',type:type.value,nullable:nullable.checked?'1':'0',defaultMode:mode.value,defaultValue:value.value,destination:copy?copy.value.trim():''});
        } else if (task==='copy' || task==='view') {
            const fields = section(form,'Include columns');
            const list = node(fields,'div','','toolbar');
            const checks = source.columns.map(c=>{
                const input = field(list,c.name,'checkbox',c.name);
                input.checked = true;
                return input;
            });
            args = ()=>({selection:JSON.stringify(checks.filter(c=>c.checked).map(c=>c.value))});
        } else if (custom) {
            const event = field(box,'Event',['INSERT','UPDATE','DELETE']);
            const timing = field(box,'Timing',['BEFORE','AFTER']);
            event.parentElement.hidden = timing.parentElement.hidden = task==='procedure';
            const body = field(form,pg && task==='trigger'?'Existing trigger function name':'Body · SQL for offline review','textarea');
            body.rows = 6;
            body.style.width = '100%';
            args = ()=>({sql:template(task,table,name.value,event.value,timing.value,body.value)});
        }
        const offline = !['copy','view'].includes(task);
        if (sqlite && (column || task==='constraint')) hint(form,'Choose a new file for a verified rebuild. The current database stays unchanged.');
        else if (offline && !sqlite && !custom && task!=='temporal') hint(form,'Review SQL or rehearse on an isolated copy.');
        else if (offline) hint(form,'SQL preview only. Test on a restored copy.');
        const confirm = field(line(form),'I verified a recovery copy','checkbox');
        confirm.parentElement.hidden = !offline || (!sqlite && !custom);
        action(line(form),'Review plan',()=>run(async()=>{
            clear();
            if (!confirm.parentElement.hidden && !confirm.checked) throw new Error('Verify a recovery copy first.');
            const input = {table,task,target:name.value,...args()};
            const result = custom?input:await request('planObject',input);
            if (signal.aborted) return;
            for (const note of result.notes || []) hint(output,note);
            function steps(label,items) {
                if (!items?.length) return;
                const list = node(section(output,label+' · '+items.length),'ol');
                for (const item of items) node(list,'li',item);
            }
            steps('Before migration',result.dependencies?.before);
            node(output,'pre',result.sql).tabIndex = 0;
            steps('After migration',result.dependencies?.after);
            const buttons = line(output);
            if (!result.copyOnly) action(buttons,'Copy SQL',()=>copyText(result.sql,'Plan copied.'));
            if (!sqlite && !custom && !result.scriptOnly && !result.canApply) action(buttons,'Rehearse on isolated copy',()=>view('recovery',input),true);
            if (result.canApply) action(buttons,result.copyOnly?'Create verified copy':'Create new object',()=>run(async()=>{
                message('Creating object…');
                const saved = await request('createObject',{...input,preview:result.token});
                output.replaceChildren();
                if (result.copyOnly) return message('Verified copy created at '+saved.id+'. Add it as a new connection.');
                await reload(profile);
                message('Created '+input.target+'. Original table retained.');
            },true),true);
            message(result.canApply?'Ready for review · Existing names block creation':'Generated for offline review · No changes applied');
        },true),true);
    }
    kind.onchange = from.onchange = ()=>run(configure);
    await configure();
}
