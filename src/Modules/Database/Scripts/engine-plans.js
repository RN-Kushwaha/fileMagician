import { action, field, hint, line, node, section } from './workbench-controls.js';
import { copyText } from '../../../Shared/Scripts/clipboard.js';

export function enginePlans(parent,pg,result,request,run,signal) {
    function script(title,task,inputs) {
        const box = section(parent,title,false);
        hint(box,'SQL preview only.');
        const controls = line(box);
        const data = inputs.map(([key,label,type='text',value])=>[key,field(controls,label,type,value)]);
        const output = node(box,'div');
        controls.oninput = ()=>output.replaceChildren();
        action(controls,'Review SQL',()=>run(async()=>{
            output.replaceChildren();
            const params = Object.fromEntries(data.map(([key,el])=>[key,el.value.trim()]));
            const plan = await request('enginePlan',{task,...params});
            if (signal.aborted) return;
            for (const note of plan.notes) hint(output,note);
            node(output,'pre',plan.sql).tabIndex = 0;
            action(output,'Copy SQL',()=>copyText(plan.sql,'Plan copied.'));
        },true));
    }
    if (!pg) script('Map an object definer','definer',[
        ['kind','Object type',['VIEW','PROCEDURE','FUNCTION','TRIGGER','EVENT']],['name','Object name'],['account','New definer · user@host']
    ]);
    if (!result.replicationEnabled) return;
    if (pg) script('Plan a subscription','subscription',[
        ['name','Subscription'],['publication','Publication'],['service','Server-side libpq service'],['slot','Existing slot']
    ]);
    else if (!result.maria) script('Configure a replica channel','replica',[
        ['name','New channel'],['host','Source host'],['port','Source port','number','3306'],['user','Replication login']
    ]);
}

export function partitionFields(box,source) {
    const mode = field(box,'Partition operation',[['Partition by key','key'],['Partition by range','range'],
        ['Add hash or key partitions','add'],['Coalesce hash or key partitions','coalesce'],['Remove partitioning','remove']]);
    const parts = field(box,'Partitions',['2','4','8','16','32','64']);
    const column = field(box,'Integer column',source.columns.map(c=>c.name));
    const bounds = field(box,'Upper bounds · comma-separated','text');
    mode.onchange = ()=>{
        parts.parentElement.hidden = ['remove','range'].includes(mode.value);
        column.parentElement.hidden = bounds.parentElement.hidden = mode.value!=='range';
    };
    mode.onchange();
    return ()=>({partitionMode:mode.value,parts:parts.value,field:column.value,bounds:bounds.value});
}

export function constraintFields(form,source,tables) {
    const row = line(form);
    const columns = source.columns.map(c=>c.name);
    const mode = field(row,'Constraint action',[['Add','add'],['Replace','replace'],['Remove','remove']]);
    const kind = field(row,'Constraint type',[['Composite unique','pair'],['First ≤ second','ordered'],['Integer range','range'],['Foreign key','foreign']]);
    const first = field(row,'First column',columns);
    const other = field(row,'Second column',columns,columns[1]);
    const min = field(row,'Minimum','number');
    const max = field(row,'Maximum','number');
    const parent = field(row,'Parent table',tables);
    const onDelete = field(row,'On delete',['RESTRICT','CASCADE','SET NULL']);
    const path = field(line(form),'New SQLite copy path','text');
    hint(form,'Only named table constraints can be changed. Inline and primary keys stay intact.');
    mode.onchange = kind.onchange = ()=>{
        const remove = mode.value==='remove';
        first.parentElement.hidden = kind.parentElement.hidden = remove;
        other.parentElement.hidden = remove || !['pair','ordered'].includes(kind.value);
        min.parentElement.hidden = max.parentElement.hidden = remove || kind.value!=='range';
        parent.parentElement.hidden = onDelete.parentElement.hidden = remove || kind.value!=='foreign';
    };
    mode.onchange();
    return ()=>({mode:mode.value,constraint:kind.value,field:first.value,other:other.value,min:min.value,max:max.value,
        parent:parent.value,onDelete:onDelete.value,destination:path.value.trim()});
}
