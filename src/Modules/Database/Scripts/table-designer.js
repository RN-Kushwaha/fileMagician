import { byId } from '../../../Shared/Scripts/api.js';

function group(parent, className='dbRule') {
    const row = document.createElement('div');
    row.className = className;
    parent.append(row);
    return row;
}

function field(parent, title, options, initial) {
    const label = document.createElement('label');
    label.textContent = title;
    const input = document.createElement(Array.isArray(options) ? 'select' : 'input');
    if (Array.isArray(options)) {
        for (const item of options) input.add(Array.isArray(item) ? new Option(...item) : new Option(item,item));
        if (initial!==undefined) input.value = initial;
    } else if (options==='checkbox') {
        input.type = 'checkbox';
        input.checked = !!initial;
    } else {
        input.size = 15;
        input.value = initial ?? '';
        input.maxLength = title==='Value' ? 1024 : 63;
    }
    label.append(input);
    parent.append(label);
    return input;
}

function button(parent, label, action) {
    const control = document.createElement('button');
    control.className = 'compactButton';
    control.type = 'button';
    control.textContent = label;
    control.onclick = action;
    parent.append(control);
    return control;
}

function card(parent,title) {
    const box = document.createElement('fieldset');
    const legend = document.createElement('legend');
    legend.textContent = title;
    box.append(legend);
    const wrapper = group(parent);
    wrapper.append(box);
    return {wrapper,box,row:group(box)};
}

function options(select, list) {
    const current = select.value;
    select.replaceChildren(...list.map(name => new Option(name,name)));
    if (list.includes(current)) select.value = current;
}

export function tableDesigner(profile, active, request, changed, message) {
    const mode = byId('dbDefinitionMode');
    const name = byId('dbDefinitionName');
    const table = byId('dbDefinitionTable');
    const columns = byId('dbDefinitionColumns');
    const rules = byId('dbConstraints');
    const add = byId('dbAddColumn');
    const keys = byId('dbExistingKeys');
    const sqlite = profile.driver==='sqlite';
    const create = () => mode.value==='create';
    let existing = [], types = [];
    const read = parent => [...parent.children].map(line => line.definition());
    const local = () => [...existing,...read(columns).map(item => item.name).filter(Boolean)];
    function sync() {
        changed();
        const names = local();
        for (const select of rules.querySelectorAll('[data-local]')) options(select,names);
        for (const row of columns.children) row.update();
    }

    function column(first=false) {
        const {wrapper,box,row} = card(columns,'Column');
        const title = field(row,'Name',null,first?'id':'');
        const type = field(row,'Type',types.map(item=>[item.split('(')[0],item]),first || !create() ? 'INT':'VARCHAR(255)');
        function number(label, initial, min, max) {
            const input = field(row,label);
            Object.assign(input,{type:'number',value:initial,min,max});
            return input;
        }
        const length = number('Length',255,1,16383);
        const precision = number('Precision',10,1,65);
        const scale = number('Scale',2,0,30);
        const primary = field(row,'Primary','checkbox',first);
        const auto = field(row,'Auto ID','checkbox',first);
        const nullable = field(row,'Nullable','checkbox',!first);
        const more = group(box);
        const preset = field(more,'Default',[['None','none'],['Literal','literal'],['Current time','now']]);
        const value = field(more,'Value');
        const move = direction => {
            if (direction===-1) columns.insertBefore(wrapper,wrapper.previousElementSibling);
            else columns.insertBefore(wrapper.nextElementSibling,wrapper);
            sync();
            title.focus();
        };
        const up = button(more,'Move up',()=>move(-1));
        const down = button(more,'Move down',()=>move(1));
        button(more,'Remove',()=>{ wrapper.remove(); sync(); add.focus(); });
        if (!create()) {
            primary.parentElement.hidden = auto.parentElement.hidden = nullable.parentElement.hidden = more.hidden = true;
        }
        wrapper.update = () => {
            length.parentElement.hidden = type.value!=='VARCHAR(255)';
            precision.parentElement.hidden = scale.parentElement.hidden = type.value!=='DECIMAL(10,2)';
            up.disabled = !wrapper.previousElementSibling;
            down.disabled = !wrapper.nextElementSibling;
            nullable.disabled = primary.checked;
            if (primary.checked) nullable.checked = false;
            preset.disabled = auto.checked;
            if (auto.checked) preset.value = 'none';
            value.parentElement.hidden = preset.value!=='literal';
        };
        wrapper.definition = () => ({name:title.value.trim(),type:type.value,primary:primary.checked,auto:auto.checked,
            length:length.valueAsNumber,precision:precision.valueAsNumber,scale:scale.valueAsNumber,
            nullable:nullable.checked,default:preset.value,value:value.value});
        wrapper.oninput = event => {
            if (event.target===auto && auto.checked) {
                primary.checked = true;
                if (!['INT','INTEGER','BIGINT'].includes(type.value)) type.value = 'INT';
            }
            if (!primary.checked || !['INT','INTEGER','BIGINT'].includes(type.value)) auto.checked = false;
            if (event.target===title) {
                const before = [...columns.children].indexOf(wrapper)+existing.length;
                const names = local();
                for (const choice of rules.querySelectorAll('[data-local]')) {
                    if (choice.selectedIndex===before && names[before]) choice.options[before].value = names[before];
                }
            }
            sync();
        };
        sync();
        return title;
    }

    function constraint(kind) {
        const foreign = kind==='foreign';
        const check = kind==='check';
        const {wrapper,box,row} = card(rules,foreign?'Foreign key':check?'Check':'Unique key');
        const title = field(row,'Constraint name');
        const actions = ['RESTRICT','NO ACTION','CASCADE','SET NULL'];
        let target, onDelete, onUpdate, comparison, value, upper, operand, other, timing, remote = [];
        const pairs = document.createElement('section');
        if (foreign) {
            target = field(row,'Reference table',profile.tables);
            onDelete = field(row,'On delete',actions);
            onUpdate = field(row,'On update',actions);
            target.onchange = async () => {
                const table = target.value;
                remote = [];
                const update = () => pairs.querySelectorAll('[data-remote]').forEach(item => options(item,remote));
                update();
                try {
                    const result = await request('structure',{table});
                    if (wrapper.isConnected && table===target.value) {
                        remote = result.columns.map(col => col.name);
                        update();
                    }
                } catch (error) { if (wrapper.isConnected && table===target.value) message(error.message,true); }
            };
            void target.onchange();
        }
        if ((foreign && (sqlite || profile.driver==='pgsql')) || (kind==='unique' && profile.driver==='pgsql')) {
            timing = field(row,'Constraint timing',[['Not deferrable',''],['Initially immediate','IMMEDIATE'],['Initially deferred','DEFERRED']]);
        }
        box.append(pairs);
        function pair() {
            const line = group(pairs);
            const source = field(line,'Column',local());
            source.dataset.local = '';
            if (foreign) field(line,'References',remote).dataset.remote = '';
            if (check) {
                comparison = field(line,'Comparison',['=','<>','>','<','>=','<=','BETWEEN','NOT BETWEEN']);
                if (create() || !sqlite) {
                    operand = field(line,'Compare with',[['Literal','literal'],['Another column','column']]);
                    other = field(line,'Other column',local());
                    other.dataset.local = '';
                }
                value = field(line,'Value');
                upper = field(line,'Upper bound');
                const update = ()=>{
                    const range = comparison.value.endsWith('BETWEEN');
                    upper.parentElement.hidden = !range;
                    if (!operand) return;
                    if (range) operand.value = 'literal';
                    operand.parentElement.hidden = range;
                    other.parentElement.hidden = operand.value!=='column';
                    value.parentElement.hidden = operand.value==='column';
                };
                comparison.onchange = update;
                if (operand) operand.onchange = update;
                update();
            } else if (pairs.children.length>1) button(line,'Remove pair',()=>{ line.remove(); changed(); title.focus(); });
            changed();
            return source;
        }
        pair();
        const tools = group(box);
        if (!check && (create() || !sqlite)) button(tools,foreign?'Add pair':'Add key column',()=>pair().focus());
        button(tools,'Remove constraint',()=>{ wrapper.remove(); changed(); byId('dbAddCheck').focus(); });
        const values = key => [...pairs.querySelectorAll('[data-'+key+']')].map(input=>input.value);
        wrapper.definition = () => ({kind,name:title.value.trim(),columns:check?values('local').slice(0,1):values('local'),operator:comparison?.value,
            upper:upper?.value,operand:operand?.value,other:other?.value,timing:timing?.value,
            value:value?.value,table:target?.value,references:values('remote'),delete:onDelete?.value,update:onUpdate?.value});
        title.focus();
    }

    async function reset() {
        existing = [];
        columns.replaceChildren();
        keys.replaceChildren();
        rules.replaceChildren();
        name.parentElement.hidden = !create();
        table.parentElement.hidden = create();
        byId('dbDefinitionFields').hidden = !create() && !sqlite;
        add.hidden = !create();
        byId('dbAddUnique').hidden = !create() && sqlite;
        byId('dbAddForeign').disabled = !profile.tables.length;
        byId('dbDefinitionHint').textContent = create() ? 'Select multiple primary columns for a composite key. Auto ID requires a single integer key.'
            : sqlite ? 'SQLite · Add a nullable column with a check or foreign key. Use Structure for unique indexes.'
            : 'Add named constraints to existing columns. The database will validate existing rows.';
        changed();
        if (create() || sqlite) column(create());
        else {
            const selected = table.value;
            try {
                const result = await request('designOptions',{table:selected});
                if (!create() && selected===table.value) {
                    existing = result.columns;
                    keys.replaceChildren();
                    if (result.constraints.length) {
                        const {row} = card(keys,'Existing constraints · Select only those to remove');
                        for (const item of result.constraints) {
                            field(row,'Drop '+item.kind+' · '+item.name,'checkbox').value = JSON.stringify(item);
                        }
                    }
                    sync();
                }
            } catch (error) { if (!create() && selected===table.value) message(error.message,true); }
        }
    }
    return {
        async start() {
            const result = await request('designOptions');
            types = result.types;
            name.value = '';
            mode.value = 'create';
            mode.options[1].disabled = !profile.tables.length;
            options(table,profile.tables);
            if (profile.tables.includes(active)) table.value = active;
            mode.onchange = table.onchange = reset;
            add.onclick = () => column().focus();
            byId('dbAddUnique').onclick = () => constraint('unique');
            byId('dbAddForeign').onclick = () => constraint('foreign');
            byId('dbAddCheck').onclick = () => constraint('check');
            await reset();

        },
        args:()=>({definition:JSON.stringify({create:create(),table:create()?name.value.trim():table.value,
            columns:read(columns),constraints:read(rules),
            remove:[...keys.querySelectorAll(':checked')].map(input=>JSON.parse(input.value))})}),
        action:()=>create()?'Create table':'Apply constraints'
    };
}
