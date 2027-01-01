import { action, hint, line, node } from './workbench-controls.js';
import { byId } from '../../../Shared/Scripts/api.js';
import { copyText } from '../../../Shared/Scripts/clipboard.js';

function csvField(value) {
    if (value === null) return '';
    const text = String(value);
    // Guard spreadsheet formulas in both headers and data. JSON preserves original strings.
    const prefix = /^(?:[\t\r\n]|\s*[=+\-@＝＋－＠])/u.test(text) && !/^-\d+(?:\.\d+)?$/.test(text) ? "'" : '';
    return '"' + prefix + text.replaceAll('"', '""') + '"';
}

function serialize(result, format) {
    const names = result.columns.map(column => column.name);
    if (format === 'csv') {
        return [names, ...result.rows].map(row => row.map(csvField).join(',')).join('\r\n') + '\r\n';
    }
    return JSON.stringify(result.rows.map(row => Object.fromEntries(names.map((key, i) => [key, row[i]]))), null, 2);
}

// Group only the captured result. Switching columns always starts from the original rows.
function startDistribution(filter) {
    const dialog = byId('dbDistribution');
    const column = byId('dbGroup');
    const search = byId('dbValueSearch');
    const order = byId('dbGroupOrder');
    const list = byId('dbDistributionList');
    let result;
    function render() {
        const index = column.selectedIndex;
        const groups = new Map();
        for (const row of result.rows) {
            const value = row[index];
            groups.set(value, (groups.get(value) ?? 0) + 1);
        }
        const text = value => value === null ? 'NULL' : value === '' ? 'Empty string' : String(value);
        const term = search.value.toLowerCase();
        const matches = [...groups].filter(([value]) => text(value).toLowerCase().includes(term));
        const collate = new Intl.Collator(undefined, {numeric:true});
        matches.sort(([a,na],[b,nb]) => (order.value === 'count' && nb - na) || collate.compare(text(a),text(b)));
        const size = result.rows.length;
        const nulls = groups.get(null) ?? 0;
        const distinct = groups.size - Number(nulls > 0);
        byId('dbDistributionStatus').textContent = distinct + ' distinct non-null · ' + nulls + ' NULL · ' +
            (groups.get('') ?? 0) + ' empty' + (matches.length ? '' : ' · No matches');
        list.replaceChildren();
        for (const [value,count] of matches) {
            const group = document.createElement('details');
            const header = document.createElement('summary');
            const label = document.createElement('span');
            const full = value === null ? 'NULL' : JSON.stringify(value);
            label.textContent = full.length > 80 ? full.slice(0,80) + '…' : full;
            header.append(label);
            const controls = document.createElement('div');
            controls.className = 'toolbar';
            const bar = document.createElement('meter');
            bar.max = size;
            bar.value = count;
            bar.setAttribute('aria-label', 'Matching rows');
            const show = document.createElement('button');
            show.type = 'button';
            show.className = 'compactButton';
            show.textContent = 'Show ' + count + (count === 1 ? ' row' : ' rows');
            show.onclick = () => { dialog.close(); filter({index,value}); };
            controls.append(bar, Math.round(count * 100 / size) + '%', show);
            const detail = document.createElement('pre');
            detail.textContent = full;
            group.append(header,detail);
            const line = document.createElement('div');
            line.className = 'databaseHeader toolbar';
            line.append(group,controls);
            list.append(line);
        }
    }
    search.oninput = column.onchange = order.onchange = render;
    for (const button of dialog.querySelectorAll('[data-dismiss]')) button.onclick = () => dialog.close();
    byId('dbShowAll').onclick = () => { dialog.close(); filter(null); };
    dialog.onclose = () => { list.replaceChildren(); result = null; };
    return entry => {
        result = entry.result;
        column.replaceChildren(...result.columns.map(({name}) => new Option(name)));
        column.selectedIndex = entry.filter?.index ?? 0;
        search.value = '';
        byId('dbResultScope').textContent = result.rows.length + ' returned rows' +
            (result.hasMore ? ' · Query limit reached' : '') + ' · Select a group to filter the grid and exports.';
        render();
        dialog.showModal();
    };
}

export function startResultTools(repaint) {
    let data, entry;
    function filter(match) {
        entry.filter = match;
        entry.scrollTop = 0;
        repaint();
        byId('dbExplore').focus();
    }
    const explore = startDistribution(filter);
    const clear = byId('dbClearResultFilter');
    clear.onclick = () => filter(null);
    byId('dbExplore').onclick = () => explore(entry);
    function download(format) {
        const type = format === 'csv' ? 'text/csv' : 'application/json';
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([serialize(data, format)], {type:type + ';charset=utf-8'}));
        link.download = 'query-result.' + format;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    }
    byId('dbSaveCsv').onclick = () => download('csv');
    byId('dbSaveJson').onclick = () => download('json');
    byId('dbCopyJson').onclick = () => copyText(serialize(data, 'json'), 'Result copied.');
    return current => {
        entry = current;
        data = entry?.result;
        byId('dbExport').hidden = !data || entry.write || data.previewOnly || !data.rows.length;
        byId('dbExportAll').hidden = !data || entry.write || !data.rows.length;
        clear.hidden = !entry?.filter;
        if (entry?.filter) {
            const {index,value} = entry.filter;
            data = {...data,rows:data.rows.filter(row => row[index] === value)};
        }
        return data;
    };
}

export function startPlan(query,bindings) {
    const dialog = byId('dbPlan');
    const status = byId('dbPlanStatus');
    const steps = byId('dbPlanSteps');
    const copy = byId('dbCopyPlan');
    const actions = byId('dbPlanActions');
    const comparison = byId('dbPlanComparison');
    const baselines = new WeakMap();
    let pending;
    dialog.onclose = () => {
        pending?.abort();
        steps.replaceChildren();
        actions.replaceChildren();
        comparison.replaceChildren();
        byId('dbPlanSql').textContent = '';
        copy.onclick = null;
    };
    for (const button of dialog.querySelectorAll('[data-dismiss]')) button.onclick = () => dialog.close();

    return async (profile, sql) => {
        if (!profile || dialog.open) return;
        const parameters = await bindings([sql]);
        if (!parameters || dialog.open) return;
        const {signal} = pending = new AbortController();
        byId('dbPlanSource').textContent = profile.name + ' · Estimates for the bounded SELECT';
        byId('dbPlanSql').textContent = sql;
        status.textContent = 'Loading query plan…';
        status.classList.remove('databaseError');
        copy.disabled = true;
        dialog.showModal();
        async function load(actual=false) {
            actions.replaceChildren();
            steps.replaceChildren();
            comparison.replaceChildren();
            copy.disabled = true;
            status.textContent = actual?'Executing bounded SELECT…':'Loading query plan…';
            try {
                if (!/^(SELECT|WITH)\b/i.test(sql)) throw new Error('Select one SELECT statement to explain.');
                const plan = await query('query', {connection:profile.id, sql, parameters, seconds:byId('dbSeconds').value,
                    explain:'1',...(actual?{actual:'1'}:{})}, signal);
                if (signal.aborted || !dialog.open) return;
                const scans = plan.steps.filter(step => step.scan).length;
                byId('dbPlanSource').textContent = profile.name+' · '+(actual?
                    (plan.driver==='sqlite'?'Estimated plan with timed read':'Executed plan')+' · '+plan.milliseconds+' ms':'Estimates for the bounded SELECT');
                const sample = {steps:plan.steps.length,scans,ms:actual?plan.milliseconds:null};
                function graph() {
                    comparison.replaceChildren();
                    const previous = baselines.get(profile);
                    if (!previous) return;
                    for (const [key,label] of [['steps','Steps'],['scans','Full scans'],['ms','Elapsed ms']]) {
                        if (sample[key]==null || previous[key]==null) continue;
                        const row = line(comparison);
                        hint(row,label+' · Baseline '+previous[key]+' · Current '+sample[key]);
                        for (const [title,value] of [['Baseline',previous[key]],['Current',sample[key]]]) {
                            const meter = node(row,'meter');
                            meter.max = Math.max(1,sample[key],previous[key]);
                            meter.value = value;
                            meter.setAttribute('aria-label',title+' '+label);
                        }
                    }
                }
                graph();
                action(actions,'Set baseline',()=>{ baselines.set(profile,sample); graph(); });
                action(actions,'Clear baseline',()=>{ baselines.delete(profile); graph(); });
                if (plan.allowAnalyze) action(actions,actual?'Show estimate':'Execute SELECT and measure',()=>load(!actual));
                status.textContent = plan.steps.length + ' steps · ' + scans + ' full table scans' +
                    (scans ? '. Check filter and join indexes. A scan can be efficient on small tables.' : '.');
                for (const [i, step] of plan.steps.entries()) {
                    const entry = document.createElement('details');
                    entry.style.setProperty('--indent', step.depth * 16 + 'px');
                    const summary = document.createElement('summary');
                    const description = [(i + 1) + '. ' + step.title];
                    if (step.index) description.push('Index ' + step.index);
                    if (step.rows != null) description.push('≈ ' + step.rows + ' rows');
                    if (step.cost != null) description.push('Cost ' + step.cost);
                    if (step.scan) description.push('Full scan');
                    summary.textContent = description.join(' · ');
                    const list = document.createElement('dl');
                    for (const [name, value] of Object.entries(step.details)) {
                        if (value == null) continue;
                        const key = document.createElement('dt');
                        key.textContent = name;
                        const item = document.createElement('dd');
                        item.textContent = typeof value === 'object' ? JSON.stringify(value) : value;
                        list.append(key, item);
                    }
                    entry.append(summary, list);
                    entry.open = i === 0;
                    steps.append(entry);
                }
                copy.disabled = false;
                copy.onclick = () => copyText(JSON.stringify(plan, null, 2), 'Plan copied.');
            } catch (error) {
                if (signal.aborted) return;
                status.textContent = error.message;
                status.classList.add('databaseError');
            }
        }
        await load();
    };
}
