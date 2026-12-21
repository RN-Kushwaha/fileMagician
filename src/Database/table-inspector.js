import { byId, fail } from '../Shared/js/api.js';

function element(tag, text) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    return node;
}

function details(label, content, open = false) {
    const group = element('details');
    group.open = open;
    group.append(element('summary', label), content);
    return group;
}

function list(items, empty) {
    if (!items.length) return element('p', empty);
    const result = element('ul');
    for (const text of items) result.append(element('li', text));
    return result;
}

const keys = {PRI:'Primary', UNI:'Unique', MUL:'Indexed'};

export function startTableInspector(request, openRows, closeDiagramInspector, schemaEditor) {
    const pane = byId('databaseInspector');
    const heading = byId('databaseInspectorTitle');
    const grid = byId('databaseStructureColumns');
    const content = byId('databaseInspectDetails');
    const status = byId('databaseInspectStatus');
    const rows = byId('databaseInspectRows');
    const close = byId('databaseInspectClose');
    const refresh = byId('databaseInspectRefresh');
    const cache = new WeakMap();
    let active;
    let requestController;

    function paint(data) {
        if (!active.diagram) schemaEditor.show(active.profile, active.table, data);
        const columnDetails = element('dl');
        let selected;
        function select(column, control) {
            selected?.setAttribute('aria-pressed', 'false');
            selected = control;
            selected.setAttribute('aria-pressed', 'true');
            const fields = [
                ['Column', column.name], ['Type', column.label], ['Nullable', column.nullable ? 'Yes' : 'No'],
                ['Key', keys[column.key] ?? '—'], ['Default', column.default ?? '—'],
                ['Collation', column.collation ?? '—'], ['Extra', column.extra || '—'], ['Comment', column.comment || '—']
            ];
            columnDetails.replaceChildren(...fields.flatMap(([label, value]) => [element('dt', label), element('dd', value)]));
        }

        if (active.diagram) {
            const fields = element('ul');
            fields.className = 'databaseInspectColumnList';
            for (const column of data.columns) {
                const control = element('button', column.name);
                control.type = 'button';
                control.title = column.label;
                control.setAttribute('aria-pressed', 'false');
                control.onclick = () => select(column, control);
                const item = element('li');
                item.append(control);
                fields.append(item);
            }
            content.replaceChildren(details('Columns · ' + data.columns.length, fields, true));
            fields.querySelector('button')?.click();
        } else {
            content.replaceChildren();
            const table = element('table');
            table.setAttribute('aria-label', 'Column definitions');
            const header = table.createTHead().insertRow();
            for (const label of ['Column', 'Type', 'Nullable', 'Key', 'Default', 'Extra']) {
                const cell = element('th', label);
                cell.scope = 'col';
                header.append(cell);
            }
            const body = table.createTBody();
            for (const column of data.columns) {
                const row = body.insertRow();
                const cell = row.insertCell();
                const control = element('button', column.name);
                control.type = 'button';
                control.setAttribute('aria-pressed', 'false');
                control.onclick = () => select(column, control);
                cell.append(control);
                for (const value of [column.label, column.nullable ? 'Yes' : 'No', keys[column.key] ?? '—',
                    column.default ?? '—', column.extra || '—']) {
                    const item = row.insertCell();
                    item.textContent = item.title = value;
                }
            }
            grid.replaceChildren(table);
            grid.querySelector('button')?.click();
        }

        const indexes = data.indexes.map(index => {
            const columns = index.columns.map(column => column.name + (column.prefix ? '(' + column.prefix + ')' : '')
                + (column.descending ? ' DESC' : '')).join(', ');
            return index.name + ' (' + columns + ') · ' + [index.unique ? 'Unique' : '', index.type].filter(Boolean).join(' · ');
        });
        const foreignKeys = data.foreignKeys.map(key => {
            const from = key.columns.map(pair => pair[0]).join(', ');
            const target = key.schema === data.schema ? key.table : key.schema + '.' + key.table;
            const to = key.columns.map(pair => pair[1]).join(', ');
            return key.name + ' · (' + from + ') → ' + target + ' (' + to + ')';
        });
        const definition = element('div');
        const copy = element('button', 'Copy definition');
        copy.type = 'button';
        copy.className = 'compactButton';
        copy.onclick = async () => {
            try {
                await navigator.clipboard.writeText(data.ddl);
                copy.textContent = 'Copied';
            } catch (error) { fail(error); }
        };
        if (data.ddl) definition.append(copy, element('pre', data.ddl));
        else definition.append(element('p', 'Table definition unavailable.'));
        content.append(details('Selected column', columnDetails, true),
            details('Indexes · ' + indexes.length, list(indexes, 'No indexes.'), true),
            details('Foreign keys · ' + foreignKeys.length, list(foreignKeys, 'No outgoing foreign keys.'), true),
            details('Table definition', definition, !active.diagram));
    }

    async function load(reload = false) {
        const target = active;
        if (!target) return;
        requestController?.abort();
        const {profile, table} = target;
        if (!cache.has(profile)) cache.set(profile, new Map());
        const tables = cache.get(profile);
        const data = !reload && tables.get(table);
        status.classList.remove('databaseError');
        status.textContent = '';
        if (data) { paint(data); return; }
        const {signal} = requestController = new AbortController();
        schemaEditor.hide();
        grid.replaceChildren();
        content.replaceChildren();
        status.textContent = 'Loading table structure…';
        refresh.disabled = true;
        try {
            const result = await request(profile.id, table, signal);
            if (signal.aborted) return;
            tables.set(table, result);
            status.textContent = '';
            paint(result);
        } catch (error) {
            if (signal.aborted) return;
            status.classList.add('databaseError');
            status.textContent = error.message;
        } finally {
            if (!signal.aborted) refresh.disabled = false;
        }
    }

    refresh.onclick = () => load(true);
    rows.onclick = () => openRows(active.profile, active.table);
    close.onclick = closeDiagramInspector;
    return {
        show(profile, table, diagram = false) {
            if (active?.profile === profile && active.table === table && active.diagram === diagram) return;
            active = {profile, table, diagram};
            if (diagram) schemaEditor.hide();
            (diagram ? byId('databaseDiagramBody') : byId('databaseStructureBody')).append(pane);
            pane.hidden = false;
            heading.textContent = table;
            heading.title = profile.schema + '.' + table;
            rows.hidden = close.hidden = !diagram;
            refresh.disabled = false;
            load();
        },
        hide() {
            requestController?.abort();
            active = undefined;
            pane.hidden = true;
            schemaEditor.hide();
        },
        invalidate(profile, table) {
            cache.get(profile)?.delete(table);
            if (active?.profile === profile && active.table === table) load(true);
        },
        refresh: () => load(true)
    };
}
