import { editModel } from './model-editor.js';

const nodeWidth = 244;
const rowHeight = 24;
const headerHeight = 33;
const margin = 32;
const columnGap = 60;
const rowGap = 60;

function element(tag, text, className) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    if (className) node.className = className;
    return node;
}

function svgElement(tag, attributes) {
    const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
    for (const [name, value] of Object.entries(attributes)) node.setAttribute(name, value);
    return node;
}

export function startSchemaDiagram(byId, requestSchema, openTable, changeConnection, inspectEntity, profiles) {
    const find = byId('dbDiagramSearch');
    const connection = byId('dbDiagramConnection');
    const summary = byId('dbDiagramStatus');
    const viewport = byId('dbDiagramViewport');
    const extent = byId('dbDiagramExtent');
    const canvas = byId('dbDiagramCanvas');
    const relationships = byId('dbDiagramRelationships');
    const keyList = byId('dbDiagramKeyList');
    const zoomOut = byId('dbDiagramZoomOut');
    const zoomIn = byId('dbDiagramZoomIn');
    const fit = byId('dbDiagramFit');
    const edit = byId('dbModelEdit');
    const model = table=>editModel(byId('dbModel'),active,profiles.get(active.connection),draw,table);
    edit.onclick = ()=>model();
    let active;
    let options = [];
    let width = 0;
    let height = 0;

    function updateZoom(value) {
        if (!active) return;
        active.zoom = Math.max(.25, Math.min(1.6, value));
        const {zoom} = active;
        canvas.style.transform = `scale(${zoom})`;
        extent.style.width = `${Math.ceil(width * zoom)}px`;
        extent.style.height = `${Math.ceil(height * zoom)}px`;
        byId('dbDiagramScale').textContent = Math.round(zoom * 100) + '%';
        zoomOut.disabled = !width || zoom <= .25;
        zoomIn.disabled = !width || zoom >= 1.6;
        fit.disabled = !width;
    }

    function draw() {
        canvas.replaceChildren();
        keyList.replaceChildren();
        width = height = 0;
        edit.disabled = !active.data || !!active.pending;
        const drafts = active.model || [];
        const data = active.data && {...active.data,tables:[...active.data.tables,...drafts],
            relationships:[...active.data.relationships,...drafts.flatMap(table=>table.relationships)]};
        const terms = active.search.toLowerCase().trim().split(/\s+/).filter(Boolean);
        const tables = data?.tables.filter(table => {
            const label = [table.name, ...table.columns.map(column => column.name)].join(' ').toLowerCase();
            return terms.every(term => label.includes(term));
        }) ?? [];
        const keys = [];
        const positions = new Map();
        summary.classList.toggle('databaseError', !!active.error);
        summary.textContent = active.pending ? 'Loading schema…' : active.error || (tables.length ? '' :
            data?.tables.length ? 'No matching tables.' : 'No accessible base tables.');
        if (tables.length) {
            const across = Math.min(3, tables.length, Math.max(1, Math.floor((viewport.clientWidth - margin + columnGap) / (nodeWidth + columnGap))));
            let top = margin;
            for (let start = 0; start < tables.length; start += across) {
                const row = tables.slice(start, start + across);
                const rowSize = Math.max(...row.map(table => headerHeight + table.columns.length * rowHeight));
                for (const [index, table] of row.entries()) {
                    positions.set(table.name, {x:margin + index * (nodeWidth + columnGap), y:top, bottom:top + rowSize,
                        columns:new Map(table.columns.map((column, position) => [column.name, position]))});
                }
                top += rowSize + rowGap;
            }
            width = margin * 2 + across * nodeWidth + (across - 1) * columnGap;
            height = top;
            const lines = svgElement('svg', {width, height, viewBox:`0 0 ${width} ${height}`, 'aria-hidden':'true'});
            const defs = svgElement('defs', {});
            const marker = svgElement('marker', {id:'databaseForeignKeyArrow', viewBox:'0 0 9 9', refX:8, refY:4.5, markerWidth:8,
                markerHeight:8, orient:'auto'});
            marker.append(svgElement('path', {d:'M 0 0 L 9 4.5 L 0 9 z', class:'databaseDiagramArrow'}));
            defs.append(marker);
            lines.append(defs);
            canvas.append(lines);
            const foreignColumns = new Map();
            for (const key of data.relationships) {
                const mapped = foreignColumns.get(key.from) ?? new Set();
                for (const [source] of key.columns) mapped.add(source);
                foreignColumns.set(key.from, mapped);
                const from = positions.get(key.from);
                const to = positions.get(key.to);
                if (!from || !to || key.columns.some(([a,b])=>!from.columns.has(a) || !to.columns.has(b))) continue;
                keys.push(key);
                for (const [source, destination] of key.columns) {
                    const sy = from.y + headerHeight + (from.columns.get(source) + .5) * rowHeight;
                    const ty = to.y + headerHeight + (to.columns.get(destination) + .5) * rowHeight
                        + (from === to && source === destination ? 5 : 0);
                    const rightward = from.x <= to.x;
                    const sx = from.x + (rightward ? nodeWidth : 0);
                    const tx = to.x + (from.x === to.x || !rightward ? nodeWidth : 0);
                    const sourceLane = sx + (rightward ? 20 : -20);
                    const targetLane = tx + (from.x === to.x || !rightward ? 20 : -20);
                    const lane = from === to ? `H ${sourceLane} V ${ty}` :
                        from.y === to.y && Math.abs(from.x - to.x) === nodeWidth + columnGap
                            ? `H ${(sx + tx) / 2} V ${ty}`
                            : `H ${sourceLane} V ${from.bottom + 22} H ${targetLane} V ${ty}`;
                    const path = svgElement('path', {d:`M ${sx} ${sy} ${lane} H ${tx}`, class:'databaseDiagramLink',
                        'marker-end':'url(#databaseForeignKeyArrow)'});
                    path.append(svgElement('title', {}));
                    path.firstChild.textContent = key.name + ' · ' + key.from + '.' + source + ' → ' + key.to + '.' + destination;
                    lines.append(path);
                }
            }
            for (const table of tables) {
                const position = positions.get(table.name);
                const card = element('section', undefined, 'databaseDiagramEntity');
                card.dataset.table = table.name;
                card.toggleAttribute('data-inspected', active.entity === table.name);
                card.style.left = position.x + 'px';
                card.style.top = position.y + 'px';
                card.style.width = nodeWidth + 'px';
                const header = element('header');
                const name = element('button', table.name, 'databaseDiagramEntityTitle');
                name.type = 'button';
                name.title = 'Open table ' + table.name;
                name.onclick = () => openTable(active, table.name);
                const inspect = element('button', 'Details', 'databaseDiagramInspect');
                inspect.type = 'button';
                inspect.setAttribute('aria-label', 'Inspect ' + table.name);
                inspect.setAttribute('aria-controls', 'dbInspector');
                inspect.setAttribute('aria-pressed', String(active.entity === table.name));
                inspect.onclick = () => inspectEntity(table.name);
                if (table.draft) {
                    name.title = 'Edit draft '+table.name;
                    name.onclick = inspect.onclick = ()=>model(table);
                    inspect.textContent = 'Draft';
                    inspect.setAttribute('aria-label','Edit draft '+table.name);
                    inspect.removeAttribute('aria-controls');
                }
                header.append(name, inspect);
                const columns = element('ul');
                for (const column of table.columns) {
                    const row = element('li');
                    const foreign = foreignColumns.get(table.name)?.has(column.name);
                    const key = column.primary ? (foreign ? 'PK/FK' : 'PK') : foreign ? 'FK' : '';
                    const badge = element('span', key, 'databaseDiagramColumnKey');
                    if (key) badge.title = column.primary ? (foreign ? 'Primary and foreign key' : 'Primary key') : 'Foreign key';
                    const name = element('span', column.name);
                    name.title = column.name + (column.nullable ? ' · Nullable' : '');
                    const type = element('code', column.type);
                    type.title = column.type;
                    row.append(badge, name, type);
                    columns.append(row);
                }
                card.append(header, columns);
                canvas.append(card);
            }
            if (!active.error && !active.pending) {
                summary.textContent = `${tables.length} of ${data.tables.length} tables · ${keys.length} ${keys.length === 1 ? 'foreign key' : 'foreign keys'}`
                    + (drafts.length?' · '+drafts.length+(drafts.length===1?' draft':' drafts'):'')
                    + (data.truncated ? ' · Metadata limit reached' : '');
            }
        }
        relationships.hidden = !keys.length;
        byId('dbDiagramKeyCount').textContent = String(keys.length);
        for (const key of keys) {
            const from = key.columns.map(pair => pair[0]).join(', ');
            const to = key.columns.map(pair => pair[1]).join(', ');
            keyList.append(element('li', `${key.name} · ${key.from} (${from}) → ${key.to} (${to})`));
        }
        updateZoom(active.zoom);
    }

    function syncConnections(profiles) {
        options = profiles;
        connection.replaceChildren(...options.map(({id, label}) => new Option(label, id)));
        if (active) connection.value = active.connection;
    }

    async function refresh(tab) {
        tab.pending?.abort();
        const {signal} = tab.pending = new AbortController();
        tab.error = '';
        if (active === tab && !tab.data) draw();
        try {
            const result = await requestSchema(tab.connection, signal);
            if (!signal.aborted) tab.data = result;
        } catch (error) {
            if (!signal.aborted) tab.error = error.message;
        } finally {
            if (!signal.aborted) {
                tab.pending = undefined;
                if (active === tab) draw();
            }
        }
    }
    connection.onchange = () => changeConnection(connection.value);
    find.oninput = () => {
        active.search = find.value;
        viewport.scrollLeft = viewport.scrollTop = 0;
        draw();
    };
    zoomOut.onclick = () => updateZoom(active.zoom / 1.2);
    zoomIn.onclick = () => updateZoom(active.zoom * 1.2);
    fit.onclick = () => updateZoom(Math.min(1, viewport.clientWidth / width, viewport.clientHeight / height));
    byId('dbDiagramRefresh').onclick = () => refresh(active);
    return {
        syncConnections,
        highlight(table) {
            for (const card of canvas.querySelectorAll('[data-table]')) {
                const selected = card.dataset.table === table;
                card.toggleAttribute('data-inspected', selected);
                card.querySelector('.databaseDiagramInspect').setAttribute('aria-pressed', String(selected));
            }
        },
        focusDetails(table) {
            const card = [...canvas.querySelectorAll('[data-table]')].find(item => item.dataset.table === table);
            (card?.querySelector('.databaseDiagramInspect') ?? find).focus();
        },
        show(tab) {
            active = tab;
            connection.value = tab.connection;
            find.value = tab.search;
            if (!tab.data && !tab.pending && !tab.error) refresh(tab);
            else draw();
            viewport.scrollLeft = tab.left ?? 0;
            viewport.scrollTop = tab.top ?? 0;
        },
        leave(tab) {
            tab.left = viewport.scrollLeft;
            tab.top = viewport.scrollTop;
            active = undefined;
        },
        refresh
    };
}
