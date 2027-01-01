import { byId } from '../../../Shared/Scripts/api.js';
import { copyText } from '../../../Shared/Scripts/clipboard.js';

function select(label, values, chosen) {
    const field = document.createElement('select');
    field.setAttribute('aria-label', label);
    field.append(...values.map(value => Array.isArray(value) ? new Option(...value) : new Option(value, value)));
    if (chosen !== undefined) field.value = chosen;
    return field;
}

function row(parent, fields, removeLabel, changed) {
    const line = document.createElement('div');
    line.className = 'dbRule';
    for (const field of fields) {
        const label = document.createElement('label');
        label.textContent = field.getAttribute('aria-label');
        label.append(field);
        line.append(label);
    }
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'compactButton';
    remove.textContent = 'Remove';
    remove.setAttribute('aria-label', removeLabel);
    remove.onclick = () => {
        const next = (line.nextElementSibling ?? line.previousElementSibling)?.querySelector('select');
        line.remove();
        changed();
        (next ?? byId({dbPairs:'dbAddPair',dbSorts:'dbAddSort',dbPredicates:'dbAddCondition'}[parent.id])).focus();
    };
    line.append(remove);
    parent.append(line);
    return fields;
}

function values(parent) {
    return [...parent.children].map(line => [...line.querySelectorAll('select,input')].map(field => field.value));
}

export function startDesigner(query, explain, openQuery) {
    const dialog = byId('dbDesigner');
    const from = byId('dbFrom');
    const join = byId('dbJoin');
    const kind = byId('dbJoinType');
    const limit = byId('dbLimit');
    const projection = byId('dbProjection');
    const search = byId('dbFindColumn');
    const status = byId('dbDesignStatus');
    const pairs = byId('dbPairs');
    const conditions = byId('dbPredicates');
    const sorts = byId('dbSorts');
    const preview = byId('dbDesignSql');
    const retry = byId('dbRetryDesign');
    const open = byId('dbOpenDesign');
    const run = byId('dbRunDesign');
    const plan = byId('dbExplainDesign');
    const copy = byId('dbCopyDesign');
    const drafts = new WeakMap();
    let tab, profile, pending, base, related, fields, quote;

    function controls(disabled) {
        for (const button of [run,open,plan,copy]) button.disabled = disabled;
    }

    const metric = byId('dbMetric');
    const measure = byId('dbMeasure');
    const title = byId('dbMetricName');
    const threshold = byId('dbThreshold');
    const minimum = byId('dbMinimum');
    const distinct = byId('dbDistinct');
    byId('dbGrandTotal').onclick = () => choose(false);
    function build() {
        if (byId('dbDesignOptions').hidden) return;
        const columns = [...projection.querySelectorAll('input:checked')].map(field => field.value);
        const matches = values(pairs);
        const filters = values(conditions);
        const order = values(sorts);
        byId('dbAddPair').disabled = matches.length >= 16;
        byId('dbAddCondition').disabled = filters.length >= 16;
        byId('dbAddSort').disabled = order.length >= 16;
        byId('dbDesignCount').textContent = columns.length + ' of ' + fields.length;

        let error = '';
        const fn = metric.value;
        const calculation = fn+'('+(distinct.checked?'DISTINCT ':'')+measure.value+')';
        for (const input of [measure,title]) input.disabled = !fn;
        byId('dbHaving').hidden = !fn;
        if (fn && measure.value==='*' && (fn!=='COUNT'||distinct.checked)) error = 'Select a measure column.';
        else if (fn && !title.value.trim()) error = 'Enter a result name.';
        else if (fn && order.some(([name])=>!columns.includes(name))) error = 'Sort by a grouping column.';
        else if ((!columns.length && !fn) || columns.length + Number(!!fn) > 128) error = 'Choose 1–128 result columns.';
        else if (related && !matches.length) error = 'Match at least one column pair to join these tables.';
        else if (!limit.validity.valid) error = 'Enter a row limit from 1 to 100.';
        else if (new Set(order.map(([name]) => name)).size !== order.length) error = 'Sort each column only once.';
        else if ([...dialog.querySelectorAll('select')].some(field => field.selectedIndex < 0)) error = 'Choose valid columns for each rule.';

        const output = fn ? [...columns,calculation+' AS '+quote(title.value)] : columns;
        let sql = 'SELECT ' + (!fn && distinct.checked?'DISTINCT ':'') + output.join(', ') + '\nFROM ' + quote(base.table);
        if (related) sql += '\n' + kind.value + ' JOIN ' + quote(related.table) + ' ON ' +
            matches.map(([a,b]) => quote(base.table) + '.' + quote(a) + ' = ' + quote(related.table) + '.' + quote(b)).join('\n  AND ');
        if (filters.length) sql += '\nWHERE ' + filters.map(([name,op,value]) =>
            name + ' ' + op + (op.startsWith('IS ') ? '' : " '" + value.replaceAll("'", "''") + "'")).join('\n  AND ');
        if (fn && columns.length) sql += '\nGROUP BY '+columns.join(', ');
        if (fn && minimum.value) sql += '\nHAVING '+calculation+' '+threshold.value+' '+minimum.value;
        if (order.length) sql += '\nORDER BY ' + order.map(([name,dir]) => name + ' ' + dir).join(', ');
        sql += '\nLIMIT ' + limit.value + ';';
        if (!error && new TextEncoder().encode(sql).length > 8192) error = 'Reduce the number of fields or conditions to fit 8 KiB.';
        preview.textContent = error ? '' : sql;
        byId('dbDesignError').textContent = error;
        controls(!!error);
        drafts.set(tab, {connection:profile.id, table:from.value, join:join.value, kind:kind.value,
            limit:limit.value, columns, matches, filters, order, metric:fn, measure:measure.value, title:title.value,
            threshold:threshold.value, minimum:minimum.value, distinct:distinct.checked});
    }

    function addPair([left,right] = []) {
        const choices = source => source.columns.map(field => field.name);
        return row(pairs, [select(base.table, choices(base), left), select(related.table, choices(related), right)], 'Remove pair', build);
    }
    function addFilter([name,op,value] = []) {
        const operator = select('Comparison', ['=','!=','>','>=','<','<=','LIKE','IS NULL','IS NOT NULL'], op);
        const input = document.createElement('input');
        input.setAttribute('aria-label', 'Value');
        input.value = value ?? '';
        input.maxLength = 1024;
        const line = row(conditions, [select(conditions.children.length ? 'And' : 'Where', fields, name),operator,input], 'Remove condition', build);
        operator.onchange = () => { input.parentElement.hidden = operator.value.startsWith('IS '); };
        operator.onchange();
        return line;
    }
    function addSort([name,dir] = []) {
        return row(sorts, [select('Sort by',fields,name),select('Direction',[['Ascending','ASC'],['Descending','DESC']],dir)], 'Remove sort', build);
    }

    function choose(checked) {
        for (const input of projection.querySelectorAll('input')) input.checked = checked;
        build();
    }
    search.oninput = () => {
        for (const label of projection.children) label.hidden = !label.textContent.toLowerCase().includes(search.value.trim().toLowerCase());
        byId('dbNoColumns').hidden = !!projection.querySelector('label:not([hidden])');
    };
    byId('dbChooseAll').onclick = () => choose(true);
    byId('dbChooseNone').onclick = () => choose(false);
    for (const [id,add] of [['dbAddPair',addPair],['dbAddCondition',addFilter],['dbAddSort',addSort]]) {
        byId(id).onclick = () => { add()[0].focus(); build(); };
    }
    dialog.oninput = event => {
        if (![from,join,search].includes(event.target)) build();
    };

    async function load(saved) {
        pending?.abort();
        const {signal} = pending = new AbortController();
        byId('dbDesignOptions').hidden = retry.hidden = true;
        kind.parentElement.hidden = !join.value;
        status.textContent = 'Loading columns and keys…';
        status.classList.remove('databaseError');
        controls(true);
        try {
            const tables = [from.value, join.value].filter(Boolean);
            const structures = await Promise.all(tables.map(table => query('structure', {connection:profile.id,table},signal)));
            if (signal.aborted || !dialog.open) return;
            [base,related] = structures;
            pairs.replaceChildren();
            conditions.replaceChildren();
            sorts.replaceChildren();
            projection.replaceChildren();
            search.value = '';
            fields = [];
            for (const source of structures) {
                for (const field of source.columns) {
                    const name = (related ? source.table + '.' : '') + field.name;
                    const id = (related ? quote(source.table) + '.' : '') + quote(field.name);
                    fields.push([name,id]);
                    const label = document.createElement('label');
                    const input = document.createElement('input');
                    input.type = 'checkbox';
                    input.value = id;
                    input.checked = saved ? saved.columns.includes(id) : fields.length <= 128;
                    label.title = field.label + (field.key ? ' · ' + field.key : '');
                    label.append(input, document.createTextNode(name));
                    projection.append(label);
                }
            }
            measure.replaceChildren(new Option('All rows','*'),...fields.map(item=>new Option(...item)));
            metric.value = saved?.metric ?? '';
            title.value = saved?.title ?? 'total';
            measure.value = saved?.measure ?? '*';
            minimum.value = saved?.minimum ?? '';
            threshold.value = saved?.threshold ?? '>=';
            distinct.checked = saved?.distinct ?? false;
            byId('dbReport').open = !!metric.value || distinct.checked;
            search.oninput();
            status.textContent = '';
            byId('dbJoinFields').hidden = !related;
            if (related) {
                const key = (a,b) => a.foreignKeys.find(fk => fk.schema === b.schema && fk.table === b.table);
                const fk = key(base,related);
                const suggested = fk?.columns ?? key(related,base)?.columns.map(([a,b]) => [b,a]);
                if (!saved) status.textContent = suggested ? 'Matched by foreign key. Review the column pairs.' : 'Choose the columns to match.';
                for (const pair of saved?.matches ?? suggested ?? [['','']]) addPair(pair);
            }
            saved?.filters.forEach(addFilter);
            saved?.order.forEach(addSort);
            byId('dbDesignOptions').hidden = false;
            build();
        } catch (error) {
            if (signal.aborted) return;
            status.textContent = error.message;
            status.classList.add('databaseError');
            retry.hidden = false;
        }
    }

    function changeSource(saved) {
        join.replaceChildren(new Option('None',''), ...profile.tables.filter(name => name !== from.value).map(name => new Option(name,name)));
        if (saved?.join && profile.tables.includes(saved.join)) join.value = saved.join;
        load(saved?.join === join.value ? saved : undefined);
    }
    from.onchange = () => changeSource();
    join.onchange = retry.onclick = () => load();
    dialog.querySelector('[data-dismiss]').onclick = () => dialog.close();
    dialog.onclose = () => pending?.abort();
    copy.onclick = () => copyText(preview.textContent, 'SQL copied.');
    plan.onclick = () => explain(profile,preview.textContent);
    open.onclick = run.onclick = event => {
        const model = drafts.get(tab);
        dialog.close();
        const next = openQuery(profile.id,preview.textContent,event.currentTarget === run);
        if (next) drafts.set(next,model);
    };
    return (connection, state, currentTable) => {
        if (!connection?.tables?.length || dialog.open) return;
        profile = connection;
        tab = state;
        const cached = drafts.get(tab);
        const saved = cached?.connection === profile.id && profile.tables.includes(cached.table) ? cached : null;
        const delimiter = profile.driver === 'pgsql' || profile.driver === 'sqlite' ? '"' : String.fromCharCode(96);
        quote = name => delimiter + name.replaceAll(delimiter,delimiter.repeat(2)) + delimiter;
        byId('dbDesignSource').textContent = profile.name + ' · ' + (profile.namespace ?? profile.schema);
        from.replaceChildren(...profile.tables.map(name => new Option(name,name)));
        if (saved || currentTable) from.value = saved?.table ?? currentTable;
        limit.value = saved?.limit ?? '25';
        kind.value = saved?.kind ?? 'LEFT';
        dialog.showModal();
        changeSource(saved);
    };
}
