import { action, field, hint, line, node, section } from './workbench-controls.js';
import { copyText } from '../../../Shared/Scripts/clipboard.js';

// Draft entities are local to one diagram tab. No SQL execution endpoint is used.
export function editModel(dialog,tab,profile,draw,selected) {
    const body = dialog.querySelector('#dbModelBody');
    const draft = tab.model ??= [];
    const mark = ['sqlite','pgsql'].includes(profile.driver)?'"':String.fromCharCode(96);
    const quote = name=>mark+name.replaceAll(mark,mark+mark)+mark;
    const schema = profile.driver==='sqlite'?'':quote(profile.namespace || profile.schema)+'.';
    const types = ['INTEGER','BIGINT','VARCHAR(255)','TEXT','DECIMAL(12,2)','DATE','TIMESTAMP'];
    const valid = name=>typeof name==='string' && /^[A-Za-z_][A-Za-z_0-9]{0,62}$/.test(name) && !/^sqlite_/i.test(name);
    function importModel(data) {
        if (data?.format!=='fileMagician-model-1' || !Array.isArray(data.tables) || !data.tables.length || data.tables.length+draft.length>32) throw new Error();
        const names = new Set([...profile.tables,...draft.map(t=>t.name)].map(s=>s.toLowerCase()));
        const added = [];
        for (const {name,columns} of data.tables) {
            if (!valid(name) || names.has(name.toLowerCase()) || !Array.isArray(columns) || !columns.length || columns.length>64) throw new Error();
            names.add(name.toLowerCase());
            const fields = new Set();
            const relationships = [];
            const clean = columns.map((field,i)=>{
                const {name:id,type,nullable,parent} = field;
                if (!valid(id) || fields.has(id.toLowerCase()) || !types.includes(type) || typeof nullable!=='boolean' ||
                    typeof parent!=='string' || (i===0 && (parent || nullable))) throw new Error();
                fields.add(id.toLowerCase());
                if (parent) {
                    const keys = [...tab.data.tables,...draft,...added].find(t=>t.name===parent)?.columns.filter(c=>c.primary);
                    if (keys?.length!==1) throw new Error();
                    relationships.push({name:'Draft · '+id,from:name,to:parent,columns:[[id,keys[0].name]]});
                }
                return {name:id,type,nullable,parent,primary:i===0};
            });
            added.push({name,columns:clean,relationships,draft:true});
        }
        draft.push(...added);
    }
    function download(text,name) {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([text+'\n'],{type:'text/plain'}));
        link.download = name;
        link.click();
        setTimeout(()=>URL.revokeObjectURL(link.href),1000);
    }
    function render(table) {
        body.replaceChildren();
        hint(body,'Design new tables in this tab. Your database stays unchanged. Save a model to resume later. Import adds tables without replacing any existing draft.');
        const nav = line(body);
        for (const item of draft) action(nav,item.name,()=>render(item),item===table);
        action(nav,'New draft',()=>render());
        const name = field(line(body),'Draft table','text',table?.name || '');
        name.disabled = !!table;
        const editor = section(body,'Columns and references');
        const rows = [];
        const parents = [...tab.data.tables,...draft.slice(0,table?draft.indexOf(table):draft.length)]
            .filter(t=>t.columns.filter(c=>c.primary).length===1);
        function add(column={}) {
            const row = line(editor);
            const key = rows.length===0;
            const title = field(row,key?'Primary key':'Column name','text',column.name || (key?'id':''));
            const type = field(row,'Column type',types,column.type);
            const nullable = field(row,'Nullable','checkbox');
            nullable.checked = column.nullable ?? !key;
            nullable.disabled = key;
            const link = field(row,'References',[['None',''],...parents.map(t=>[t.name+'.'+t.columns.find(c=>c.primary).name,t.name])],column.parent);
            link.parentElement.hidden = key;
            if (key && table) title.disabled = type.disabled = true;
            const entry = ()=>({name:title.value.trim(),type:type.value,nullable:nullable.checked,primary:key,parent:link.value});
            rows.push(entry);
            if (!key) action(row,'Remove',()=>{ rows.splice(rows.indexOf(entry),1); row.remove(); });
        }
        for (const col of table?.columns || [{}]) add(col);
        const buttons = line(body);
        const status = hint(body,'Check referenced column types, lengths and collations before applying the script.');
        status.setAttribute('role','status');
        action(buttons,'Add field',()=>{ if (rows.length<64) add(); });
        action(buttons,'Show in diagram',()=>{
            const id = name.value.trim();
            const columns = rows.map(read=>read());
            if (!valid(id) || columns.some(c=>!valid(c.name))) return status.textContent = 'Use simple names up to 63 characters.';
            if (new Set(columns.map(c=>c.name.toLowerCase())).size!==columns.length) return status.textContent = 'Choose distinct column names.';
            if (!table && [...profile.tables,...draft.map(t=>t.name)].some(n=>n.toLowerCase()===id.toLowerCase())) return status.textContent = 'This table name is already in use.';
            if (!table && draft.length>=32) return status.textContent = 'Use up to 32 draft tables.';
            const relationships = columns.filter(c=>c.parent).map(c=>({name:'Draft · '+c.name,from:id,to:c.parent,
                columns:[[c.name,parents.find(t=>t.name===c.parent).columns.find(f=>f.primary).name]]}));
            const model = {name:id,columns,relationships,draft:true};
            if (table) draft[draft.indexOf(table)] = model;
            else draft.push(model);
            dialog.close();
            draw();
        },true);
        if (table) action(buttons,'Remove draft',()=>{
            if (draft.some(t=>t.relationships.some(r=>r.to===table.name))) return status.textContent = 'Remove dependent draft references first.';
            draft.splice(draft.indexOf(table),1);
            draw();
            render();
        });
        const files = section(body,'Model files',false);
        const tools = line(files);
        const file = field(tools,'Import model','file');
        file.accept = '.json';
        action(tools,'Add from file',async()=>{
            const source = file.files[0];
            if (!source || source.size>1048576) return status.textContent = 'Select a model JSON file up to 1 MiB.';
            try {
                const data = JSON.parse(await source.text());
                if (!file.isConnected || !dialog.open) return;
                importModel(data);
                dialog.close();
                draw();
            } catch { status.textContent = 'Check the model format, table names, types and references. Existing drafts are preserved.'; }
        });
        if (!draft.length) return;
        action(tools,'Save model',()=>download(JSON.stringify({format:'fileMagician-model-1',tables:draft.map(({name,columns})=>({name,columns}))},null,2),'model.json'));
        const sql = draft.map(t=>{
            const definitions = t.columns.map(c=>quote(c.name)+' '+c.type+(c.primary?' PRIMARY KEY':c.nullable?'':' NOT NULL'));
            for (const fk of t.relationships) {
                const [[from,to]] = fk.columns;
                definitions.push('FOREIGN KEY ('+quote(from)+') REFERENCES '+schema+quote(fk.to)+' ('+quote(to)+')');
            }
            return 'CREATE TABLE '+schema+quote(t.name)+' (\n  '+definitions.join(',\n  ')+'\n);';
        }).join('\n\n');
        const preview = section(body,'SQL for tables shown in diagram');
        node(preview,'pre',sql).tabIndex = 0;
        const exports = line(preview);
        action(exports,'Copy DDL',()=>copyText(sql,'DDL copied.'));
        action(exports,'Download DDL',()=>download(sql,'model.sql'));
    }
    render(selected);
    dialog.querySelector('[data-dismiss]').onclick = ()=>dialog.close();
    dialog.onclose = ()=>body.replaceChildren();
    dialog.showModal();
}
