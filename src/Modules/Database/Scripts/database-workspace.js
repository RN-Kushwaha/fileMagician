import { ChevronDown, ChevronLeft, ChevronRight, ChevronUp, ClipboardPaste, Code, Columns3, Copy, Maximize, Minus, createIcons, Database, Ellipsis, History, Layers, ListChecks, ListFilter, PanelTop, Pencil, Play, Plug, Plus, RefreshCw, Save, Search, Star, Table2, Trash2, Workflow, X } from 'lucide';
import { byId, fail, notify, request } from '../../../Shared/Scripts/api.js';
import { protectDatabaseDrafts } from '../../../Shared/Scripts/session.js';
import { decide, hidePanel, showPanel } from '../../../Shared/Scripts/panels.js';
import { copyText } from '../../../Shared/Scripts/clipboard.js';
import { pageParams, routeUrl, withSettingsState } from '../../../Shared/Scripts/routes.js';
import { startSidebarResize } from '../../../Shared/Scripts/sidebarResize.js';
import { startSchemaDiagram } from './schema-diagram.js';
import { startTableInspector } from './table-inspector.js';
import { startSchemaEditor } from './schema-editor.js';
import { startSqlEditor } from './sql-editor.js';
import { field } from './workbench-controls.js';
import { startWorkbench } from './workbench.js';
import { startDatabaseTools } from './database-tools.js';
import { startDesigner } from './query-designer.js';
import { startResultTools, startPlan } from './query-tools.js';
import { rowActions, startRowEditor } from './row-editor.js';

const operators = {equals:'Equals', contains:'Contains', null:'Is NULL', 'not-null':'Is not NULL'};
const sidebar = byId('dbSidebar');
const profiles = new Map();
const tableList = byId('dbTableList');
const picker = byId('dbConnectionPicker');
const connectionMenu = byId('dbConnectionMenu');
const menuButton = byId('dbConnectionMenuButton');
const status = byId('dbStatus');
const grid = byId('dbGrid');
const databaseReadOnly = document.body.dataset.databaseReadonly === '1';
const structure = byId('dbStructure');
const findRow = byId('dbFindRow');
const pager = byId('dbPager');
const previous = byId('dbPrevious');
const next = byId('dbNext');
const filters = byId('dbFilters');
const filterPanel = byId('dbFilterPanel');
const filterRows = byId('dbFilterRows');
const filterToggle = byId('dbFilterToggle');
const addFilter = byId('dbAddFilter');
const icons = {ChevronDown, ChevronLeft, ChevronRight, ChevronUp, ClipboardPaste, Code, Columns3, Copy, Maximize, Minus, Database, Ellipsis, History, Layers, ListChecks, ListFilter, PanelTop, Pencil, Play, Plug, Plus, RefreshCw, Save, Search, Star, Table2, Trash2, Workflow, X};
const refreshIcons = root => createIcons({root, icons});
// Keep only timing and outcome, bounded by profile lifetime in this page.
const timings = new WeakMap();
async function query(operation, fields = {}, signal) {
    const profile = operation==='query' && profiles.get(fields.connection);
    const start = performance.now();
    let success = false, fingerprint;
    try {
        const result = await request(routeUrl('databaseApi'), {operation, ...fields}, {signal, cache:'no-store'});
        if (profile?.historyDays) fingerprint = result.fingerprint;
        success = true;
        return result;
    } finally {
        if (profile && !signal?.aborted) {
            const samples = timings.get(profile) || [];
            samples.unshift({time:new Date().toLocaleTimeString(),kind:fields.actual?'Actual plan':fields.explain?'Estimate':fields.calculation?'Report':'Read',
                fingerprint,ms:Math.round(performance.now()-start),outcome:success?'Complete':'Failed or stopped'});
            timings.set(profile,samples.slice(0,100));
        }
    }
}
let selected;
const tabs = [];
const tabList = byId('dbTabs');
let activeTab;
let lastTable;
let nextTabId = 0;
let nextQueryName = 0;
let catalogRequest;
let catalogLoaded = false;
let catalogError = '';
let connectionForm;
let queryEditor;
let schemaDiagram;
let tableInspector;
let rowEditor;
let lastDiagram;
let databaseView = 'idle';
let currentConnection;
let restoringUrl = false;
let editRequest;
const findTable = byId('dbFindTable');
let renderedProfile;
let renderedTables;
let renderedLink;
const connectionStatus = byId('dbConnectionsStatus');
const pinsKey = 'fileMagician.databasePins:' + document.body.dataset.routeBase + document.body.dataset.shortcutScope;
const pins = new Set();
try {
    for (const id of JSON.parse(localStorage.getItem(pinsKey) ?? '[]')) pins.add(id);
} catch { /* Pins are optional browser preferences. */ }

function element(tag, text) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    return node;
}

function icon(name) {
    const node = element('i');
    node.dataset.lucide = name;
    node.setAttribute('aria-hidden', 'true');
    return node;
}

function button(label, name) {
    const node = element('button');
    node.type = 'button';
    node.className = 'iconButton';
    node.title = label;
    node.setAttribute('aria-label', label);
    node.append(icon(name));
    return node;
}

function connectionParams(connection) {
    const profile = profiles.get(connection);
    if (!profile) return {};
    const db = profile.schema;
    const duplicate = [...profiles.values()].some(other => other !== profile && other.schema === db);
    return duplicate ? {db, connection} : {db};
}

function currentDatabaseParams() {
    const params = connectionParams(activeTab?.connection ?? currentConnection);
    if (databaseView === 'schema') {
        params.view = 'schema';
        if (activeTab.entity) params.entity = activeTab.entity;
    }
    if (databaseView === 'query') {
        params.view = 'query';
        params.query = activeTab.number;
    }
    if (databaseView === 'browse') {
        params.table = selected.table;
        if (selected.mode === 'columns') params.view = 'columns';
        else if (selected.selectedId !== undefined) params.id = selected.selectedId;
        const page = selected.requestedPage ?? selected.page;
        if (page > 1) params.page = page;
        if (selected.sort) {
            params.sort = selected.sort;
            if (selected.direction === 'desc') params.dir = 'desc';
        }
    }
    return params;
}

function databaseUrl(params) {
    return withSettingsState(routeUrl('database', params));
}

function writeDatabaseUrl(params = currentDatabaseParams(), replace = false, form = false) {
    if (restoringUrl) return;
    editRequest?.abort();
    const url = databaseUrl(params);
    if (url.href === location.href) return;
    const state = {...history.state, databaseForm:form};
    history[replace ? 'replaceState' : 'pushState'](state, '', url);
}

function showConnection(profile, message) {
    if (activeTab && databaseView !== 'idle') leaveTab();
    activeTab = selected = undefined;
    selectConnection(profile?.id);

    showDatabaseView('idle');
    tableInspector.hide();
    const empty = catalogLoaded && !profiles.size;
    byId('dbEmptyStatus').textContent = message ?? (profile
        ? 'Select a table in ' + profile.schema + '.'
        : empty ? 'No database connections yet. Add a connection to get started.'
        : catalogError ? 'Could not load database connections. Retry to continue.'
        : catalogLoaded ? 'Select a database connection in the sidebar.' : 'Loading database connections…');
    byId('dbEmptyAdd').hidden = !empty || !!message;
    byId('dbEmptyRetry').hidden = !catalogError || profiles.size > 0 || !!message;
}

function connectionReady(id) {
    const profile = profiles.get(id);
    return !!profile && Array.isArray(profile.tables) && !profile.pending && !profile.error;
}

function updateConnectionActions() {
    const ready = connectionReady(currentConnection);
    byId('dbNewQuery').disabled = !ready;
    byId('dbAdmin').disabled = byId('dbLibrary').disabled = !ready;
    byId('dbCreate').disabled = !ready;
    byId('dbTransfer').disabled = !ready || (databaseReadOnly && !profiles.get(currentConnection).tables.length);
    byId('dbTabbar').hidden = !ready && !tabs.length;
    byId('dbSchemaToggle').disabled = !ready;
    byId('dbObjectsToggle').disabled = !ready;
    queryEditor?.syncConnections();
}

function syncTableViews() {
    const data = byId('dbRowsMode');
    const structure = byId('dbColumnsMode');
    data.disabled = structure.disabled = !lastTable;
    data.setAttribute('aria-pressed', String(databaseView === 'browse' && selected?.mode === 'rows'));
    structure.setAttribute('aria-pressed', String(databaseView === 'browse' && selected?.mode === 'columns'));
}

function showDatabaseView(view) {
    databaseView = view;
    byId('dbEmpty').hidden = view !== 'idle';
    byId('dbBrowse').hidden = view !== 'browse';
    byId('dbQueryView').hidden = view !== 'query';
    byId('dbDiagram').hidden = view !== 'schema';
    byId('dbSchemaToggle').setAttribute('aria-pressed', String(view === 'schema'));
    syncTableViews();
    if (view !== 'query' && view !== 'browse') queryEditor.hideControls();
    byId('dbTableSqlToggle').hidden = view !== 'browse' || selected?.mode === 'columns';
    byId('dbTitle').textContent = activeTab?.title ?? 'Database';
    for (const tab of tabs) {
        const current = view !== 'idle' && tab === activeTab;
        tab.element.toggleAttribute('data-active', current);
        tab.trigger.setAttribute('aria-selected', String(current));
        tab.trigger.tabIndex = current || (view === 'idle' && tab === activeTab) ? 0 : -1;
    }
    if (!activeTab && tabs.length) tabs[0].trigger.tabIndex = 0;
    filterToggle.hidden = view !== 'browse' || !selected?.columns.length;
    if (view !== 'browse') setFiltersOpen(false);
}

function setStatus(message, error = false) {
    status.hidden = !message;
    status.classList.toggle('databaseError', error);
    status.textContent = message;
    byId('dbRetryRows').hidden = !error;
}

function setFiltersOpen(open) {
    if (open) showPanel(filterPanel, filterToggle);
    else hidePanel(filterPanel);
    filterToggle.setAttribute('aria-expanded', String(open));
}
filterPanel.addEventListener('closing', () => filterToggle.setAttribute('aria-expanded', 'false'));

function filterCount() {
    addFilter.disabled = filterRows.children.length >= 5;
    const count = selected.filters.length;
    const label = count ? `Filters (${count})` : 'Filters';
    filterToggle.querySelector('span').textContent = label;
    filterToggle.setAttribute('aria-label', label);
}

function appendFilter(filter = {}) {
    const row = element('div');
    row.className = 'dbFilterRow';
    const column = element('select');
    const operator = element('select');
    const value = element('input');
    column.setAttribute('aria-label', 'Filter column');
    operator.setAttribute('aria-label', 'Filter operator');
    value.setAttribute('aria-label', 'Filter value');
    value.placeholder = 'Value';
    value.maxLength = 256;
    for (const {name} of selected.columns) column.add(new Option(name, name));
    if (filter.column !== undefined) column.value = filter.column;
    function updateOperators(preferred) {
        const choices = selected.columns.find(item => item.name === column.value).operators;
        operator.replaceChildren(...choices.map(key => new Option(operators[key], key)));
        if (choices.includes(preferred)) operator.value = preferred;
        updateValue();
    }
    function updateValue() {
        value.hidden = ['null', 'not-null'].includes(operator.value);
        value.parentElement.hidden = value.hidden;
    }
    const field = (name, input) => {
        const label = element('label', name);
        label.className = 'compactField';
        label.append(input);
        return label;
    };
    const remove = button('Remove filter', 'x');
    row.append(field('Column', column), field('Operator', operator), remove, field('Value', value));
    column.onchange = () => updateOperators(operator.value);
    operator.onchange = updateValue;
    updateOperators(filter.operator);
    value.value = filter.value ?? '';
    remove.onclick = () => { row.remove(); filterCount(); addFilter.focus(); };
    filterRows.append(row);
    refreshIcons(row);
    filterCount();
    return column;
}

function selectedRows(tab) {
    const ids = tab.multiRows ?? [tab.selectedId];
    return ids.filter(id => tab.result?.rowIds?.includes(id));
}

function syncRowSelection(tab) {
    const result = tab.result;
    const ids = selectedRows(tab);
    byId('dbRowActions').hidden = !result?.insertable;
    for (const action of ['Edit', 'Duplicate']) byId('db' + action + 'Row').disabled = ids.length !== 1;
    const remove = byId('dbDeleteRow');
    remove.disabled = !ids.length;
    remove.title = ids.length > 1 ? `Delete ${ids.length} selected rows` : 'Delete selected row';
    remove.setAttribute('aria-label', remove.title);
    const bulk = byId('dbBulkEdit');
    bulk.hidden = !result?.batchEditable;
    bulk.disabled = ids.length < 2;
    byId('dbSelectionCount').textContent = ids.length > 1 ? `${ids.length} selected` : '';
    for (const row of grid.querySelectorAll('tr[data-row-id]')) {
        const active = ids.includes(row.dataset.rowId);
        row.toggleAttribute('data-selected', active);
        row.querySelector('button').setAttribute('aria-pressed', String(active));
    }
}

function selectRow(tab, id, toggle = false) {
    const ids = toggle && tab.result?.batchEditable ? selectedRows(tab) : [];
    const next = ids.includes(id) ? ids.filter(value => value !== id) : [...ids, id];
    tab.multiRows = next.length > 1 ? next : undefined;
    tab.selectedId = next.length === 1 ? next[0] : undefined;
    syncRowSelection(tab);
    writeDatabaseUrl();
}

function draftRows(draft) {
    return [...draft].map(([id, row]) => ({id, revision:row.revision, changes:[...row.changes.values()]}));
}

function syncCellDraft(tab) {
    const count = tab.cellDraft ? [...tab.cellDraft.values()].reduce((total, row) => total + row.changes.size, 0) : 0;
    tab.element.toggleAttribute('data-cell-draft', count > 0);
    if (tab !== selected) return;
    byId('dbDraftBar').hidden = !count;
    byId('dbDraftCount').textContent = `${count} ${count === 1 ? 'cell' : 'cells'} staged`;
    byId('dbSaveDraft').disabled = byId('dbDiscardDraft').disabled = !!tab.savingCells;
}

function paintDraftCell(cell, tab, id, column, raw) {
    const change = tab.cellDraft?.get(id)?.changes.get(column);
    const value = !change ? raw : change.mode === 'value' ? change.value : change.mode === 'default' ? 'DEFAULT' : null;
    const text = cell.querySelector('.databaseCellValue');
    text.textContent = value ?? 'NULL';
    text.classList.toggle('databaseNull', value === null);
    text.title = value ?? '';
    cell.toggleAttribute('data-staged', !!change);
}

function stageCellChanges(tab, rows, changes) {
    if (tab.savingCells) throw new Error('Wait for the current save to finish.');
    const draft = new Map(tab.cellDraft);
    for (const {id, revision} of rows) {
        const previous = draft.get(id);
        if (previous && previous.revision !== revision && changes.some(change => change.mode !== 'keep')) {
            throw new Error('This row changed since you started editing it. Revert the staged cells in this row before editing it again.');
        }
        const fields = new Map(previous?.changes);
        for (const change of changes) {
            if (change.mode === 'keep') fields.delete(change.name);
            else fields.set(change.name, change);
        }
        if (fields.size) draft.set(id, {revision:previous?.revision ?? revision, changes:fields});
        else draft.delete(id);
    }
    const payload = draftRows(draft);
    if (payload.length > 250 || payload.reduce((total, row) => total + row.changes.length, 0) > 1000
        || new TextEncoder().encode(JSON.stringify(payload)).length > 1048576) {
        throw new Error('Save the staged changes before adding more. Each save supports up to 250 rows, 1,000 cells, and 1 MiB.');
    }
    tab.cellDraft = draft;
    syncCellDraft(tab);
    if (tab !== selected) return;
    for (const row of grid.querySelectorAll('tr[data-row-id]')) {
        if (!rows.some(({id}) => id === row.dataset.rowId)) continue;
        const index = tab.result.rowIds.indexOf(row.dataset.rowId);
        [...row.querySelectorAll('td.databaseValueCell')].forEach((cell, column) => {
            paintDraftCell(cell, tab, row.dataset.rowId, tab.result.columns[column].name, tab.result.rows[index][column]);
        });
    }
}

async function saveCellDraft(tab) {
    if (!tab?.cellDraft?.size || tab.savingCells) return;
    if (tab.staleConnection) return fail(new Error('This database connection changed. Discard the staged edits and reopen the table.'));
    tab.savingCells = true;
    syncCellDraft(tab);
    try {
        await query('rowWrite', {
            connection:tab.connection, table:tab.table, action:'edit', staged:'1', batch:JSON.stringify(draftRows(tab.cellDraft))
        });
        tab.cellDraft.clear();
        if (tab === selected) await loadRows(tab.requestedPage ?? tab.page);
        else tab.rowsNeedRefresh = true;
        notify('Table changes saved.');
    } catch (error) {
        fail(error);
    } finally {
        tab.savingCells = false;
        syncCellDraft(tab);
    }
}

function renderGrid(result, state, scrollLeft, target = grid) {
    const table = element('table');
    table.setAttribute('aria-label', state.table);
    const colgroup = element('colgroup');
    const head = table.createTHead().insertRow();
    const body = table.createTBody();
    const columns = result.columns.map(({name}) => {
        const col = element('col');
        col.style.width = (state.widths.get(name) ?? 160) + 'px';
        return col;
    });
    table.prepend(colgroup);
    const numberColumn = element('col');
    numberColumn.className = 'databaseGridNumber';
    colgroup.append(numberColumn, ...columns, element('col'));
    const numberHeader = element('th', '#');
    numberHeader.scope = 'col';
    numberHeader.setAttribute('aria-label', 'Row number');
    numberHeader.className = 'databaseRowNumber';
    head.append(numberHeader);
    function sizeTable() {
        table.style.width = columns.reduce((width, col) => width + parseInt(col.style.width, 10), 44) + 'px';
    }
    sizeTable();
    result.columns.forEach(({name, label, sortable}, index) => {
        const header = element('th');
        header.scope = 'col';
        const heading = sortable ? element('button') : element('span');
        heading.className = 'databaseColumnLabel';
        heading.title = `${name} (${label})`;
        heading.append(element('span', name));
        if (sortable) {
            heading.type = 'button';
            heading.onclick = () => {
                state.direction = state.sort === name && state.direction === 'asc' ? 'desc' : 'asc';
                state.sort = name;
                loadRows(1, name);
            };
            if (state.sort === name) {
                header.setAttribute('aria-sort', state.direction === 'asc' ? 'ascending' : 'descending');
                heading.append(icon(state.direction === 'asc' ? 'chevron-up' : 'chevron-down'));
            }
        }
        const grip = element('span');
        grip.className = 'databaseColumnGrip';
        grip.tabIndex = 0;
        grip.title = 'Drag or use the arrow keys to resize';
        grip.setAttribute('role', 'separator');
        grip.setAttribute('aria-label', 'Resize ' + name);
        grip.setAttribute('aria-orientation', 'vertical');
        grip.setAttribute('aria-valuemin', '64');
        grip.setAttribute('aria-valuemax', '1000');
        const col = columns[index];
        grip.setAttribute('aria-valuenow', parseInt(col.style.width, 10));
        function resize(width) {
            const value = Math.min(1000, Math.max(64, Math.round(width)));
            state.widths.set(name, value);
            col.style.width = value + 'px';
            grip.setAttribute('aria-valuenow', value);
            sizeTable();
        }
        grip.onpointerdown = event => {
            if (event.button !== 0) return;
            event.preventDefault();
            const start = event.clientX;
            const width = parseInt(col.style.width, 10);
            grip.setPointerCapture(event.pointerId);
            grip.onpointermove = move => resize(width + move.clientX - start);
            grip.onlostpointercapture = () => { grip.onpointermove = null; };
        };
        grip.onkeydown = event => {
            if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
            event.preventDefault();
            resize(parseInt(col.style.width, 10) + (event.key === 'ArrowRight' ? 16 : -16));
        };
        header.append(heading, grip);
        head.append(header);
    });
    const trailingHeader = element('th');
    trailingHeader.setAttribute('aria-hidden', 'true');
    head.append(trailingHeader);
    const offset = result.offset ?? 0;
    for (const [index, values] of result.rows.entries()) {
        const row = body.insertRow();
        const rowNumber = String(offset + index + 1);
        const number = element('th', rowNumber);
        const id = target === grid ? result.rowIds?.[index] : null;
        if (typeof id === 'string') {
            row.dataset.rowId = id;
            row.onclick = event => {
                if (event.target.closest('button') || String(getSelection())) return;
                const toggle = event.ctrlKey || event.metaKey;
                if (!toggle && state.multiRows?.includes(id)) return;
                selectRow(state, id, toggle);
            };
            const control = element('button', rowNumber);
            control.type = 'button';
            control.setAttribute('aria-label', 'Select row ' + rowNumber);
            control.title = result.batchEditable ? 'Toggle row ' + rowNumber + ' selection' : 'Select row ' + rowNumber;
            control.onclick = () => selectRow(state, id, true);
            number.replaceChildren(control);
        }
        number.scope = 'row';
        number.className = 'databaseRowNumber';
        row.append(number);
        for (const [index, value] of values.entries()) {
            const cell = row.insertCell();
            const column = result.columns[index];
            const text = element('span', value ?? 'NULL');
            text.className = value === null ? 'databaseCellValue databaseNull' : 'databaseCellValue';
            if (value !== null) text.title = value;
            const actions = element('span');
            actions.className = 'databaseCellActions';
            const copy = button(`Copy ${column.name} value`, 'copy');
            copy.onclick = () => copyText(text.textContent, 'Cell copied.');
            actions.append(copy);
            if (typeof id === 'string' && result.batchEditable && column.key !== 'PRI' && column.editable !== false && !databaseReadOnly) {
                const edit = button(`Edit ${column.name} value`, 'pencil');
                const open = () => {
                    if (state !== selected || state.pending || state.savingCells) return;
                    const ids = selectedRows(state);
                    const batch = ids.length > 1 && ids.includes(id) ? ids : undefined;
                    rowEditor.show(state, 'edit', id, batch, {column:column.name, anchor:edit});
                };
                edit.onclick = open;
                cell.ondblclick = event => {
                    if (!event.target.closest('button')) open();
                };
                actions.append(edit);
            }
            cell.classList.add('databaseValueCell');
            cell.append(text, actions);
            if (typeof id === 'string') paintDraftCell(cell, state, id, column.name, value);
        }
        row.insertCell().setAttribute('aria-hidden', 'true');
    }
    target.replaceChildren(table);
    target.hidden = false;
    target.scrollLeft = scrollLeft;
    refreshIcons(target);
}

function filterVisibleRows(state) {
    const terms = (state.rowSearch ?? '').trim().toLowerCase().split(/\s+/).filter(Boolean);
    const rows = [...(grid.querySelector('tbody')?.rows ?? [])];
    let matches = 0;
    for (const row of rows) {
        const text = [...row.querySelectorAll('.databaseCellValue')].map(cell => cell.textContent).join(' ').toLowerCase();
        row.hidden = !terms.every(term => text.includes(term));
        if (!row.hidden) matches++;
    }
    byId('dbRowCount').textContent = terms.length ? `${matches} of ${rows.length} rows on this page`
        : `${rows.length} ${rows.length === 1 ? 'row' : 'rows'} on this page`;
}

function paintTable(state) {
    if (state !== selected || databaseView !== 'browse') return;
    syncCellDraft(state);
    if (state.pending) grid.setAttribute('aria-busy', 'true');
    else grid.removeAttribute('aria-busy');
    const hasResult = !!state.result && !state.error;
    const showColumns = state.mode === 'columns';
    syncTableViews();
    findRow.value = state.rowSearch ?? '';
    if (showColumns) setFiltersOpen(false);
    structure.hidden = !showColumns;
    grid.hidden = !hasResult || showColumns;
    if (hasResult && !showColumns) {
        renderGrid(state.result, state, state.scrollLeft ?? 0);
        grid.scrollTop = state.scrollTop ?? 0;
        filterVisibleRows(state);
        syncRowSelection(state);
    }
    pager.hidden = !hasResult || showColumns;
    byId('dbRowDuration').textContent = state.elapsed === undefined ? '' : state.elapsed + ' ms';
    byId('dbPage').textContent = `Page ${state.page}`;
    previous.disabled = !!state.pending || state.page <= 1;
    next.disabled = !!state.pending || !state.result?.hasNext;
    filterToggle.hidden = !state.columns.length;
    filterCount();
    const result = state.result;
    const message = state.pending ? 'Loading rows…' : state.error || (result?.limitReached
        ? 'Page limit reached. Narrow the results with filters.' : result?.rows.length ? '' : 'No rows match.');
    setStatus(showColumns ? '' : message, !showColumns && !!state.error);
    queryEditor.paintLayout(state);
    syncInspector();
}

async function loadRows(page, focusColumn) {
    const state = selected;
    if (!state) return;
    state.multiRows = undefined;
    state.pending?.abort();
    const {signal} = state.pending = new AbortController();
    state.requestedPage = page;
    if (!byId('dbRowDialog').hasAttribute('open')) writeDatabaseUrl();
    state.error = '';
    previous.disabled = next.disabled = true;
    grid.setAttribute('aria-busy', 'true');
    if (state.mode !== 'columns') setStatus('Loading rows…');
    const started = performance.now();
    try {
        const fields = {connection:state.connection, table:state.table, page, filters:JSON.stringify(state.filters)};
        if (state.sort !== undefined) Object.assign(fields, {sort:state.sort, direction:state.direction});
        const result = await query('rows', fields, signal);
        if (signal.aborted) return;
        if (state === selected && databaseView === 'browse' && !grid.hidden && !byId('dbTablePreview').hidden) {
            state.scrollLeft = grid.scrollLeft;
            state.scrollTop = grid.scrollTop;
        }
        state.columns = result.columns;
        state.page = result.page;
        state.result = result;
        state.elapsed = Math.round(performance.now() - started);
    } catch (error) {
        if (signal.aborted) return;
        state.error = error.message;
    } finally {
        if (!signal.aborted) {
            state.pending = undefined;
            paintTable(state);
            if (state === selected && databaseView === 'browse' && focusColumn !== undefined && document.activeElement === document.body) {
                const index = state.columns.findIndex(({name}) => name === focusColumn);
                grid.querySelectorAll('thead th')[index + 1]?.querySelector('button')?.focus({preventScroll:true});
            }
        }
    }
}

function updateTableTabTooltips() {
    const tables = tabs.filter(tab => tab.kind === 'table');
    for (const tab of tables) {
        const ambiguous = tables.some(other => other !== tab && other.table === tab.table);
        const profile = profiles.get(tab.connection);
        tab.trigger.title = ambiguous ? (profile ? profileLabel(profile) : tab.schema) + ' / ' + tab.table : tab.title;
    }
}

function addTab(tab) {
    const wrapper = element('div');
    wrapper.className = 'databaseTab';
    const trigger = element('button');
    trigger.type = 'button';
    trigger.className = 'databaseTabLabel';
    trigger.id = 'db-tab-' + ++nextTabId;
    trigger.title = tab.title;
    trigger.setAttribute('role', 'tab');
    trigger.setAttribute('aria-controls', tab.kind === 'table' ? 'dbBrowse' : tab.kind === 'schema' ? 'dbDiagram' : 'dbQueryView');
    trigger.append(icon(tab.kind === 'table' ? 'table-2' : tab.kind === 'schema' ? 'workflow' : 'code'), element('span', tab.title));
    trigger.onclick = () => activateTab(tab);
    trigger.onkeydown = event => {
        const index = tabs.indexOf(tab);
        const target = {
            ArrowLeft:tabs[(index + tabs.length - 1) % tabs.length],
            ArrowRight:tabs[(index + 1) % tabs.length],
            Home:tabs[0], End:tabs.at(-1)
        }[event.key];
        if (target) {
            event.preventDefault();
            activateTab(target, true);
        } else if (event.key === 'Delete') {
            event.preventDefault();
            closeWorkbenchTab(tab, trigger);
        }
    };
    const close = button('Close ' + (tab.kind === 'table' ? 'table ' : '') + tab.title, 'x');
    close.classList.add('databaseTabClose');
    close.onclick = () => closeWorkbenchTab(tab, close);
    wrapper.append(trigger, close);
    Object.assign(tab, {element:wrapper, trigger});
    tabs.push(tab);
    if (tab.kind === 'table') updateTableTabTooltips();
    tabList.append(wrapper);
    byId('dbTabbar').hidden = false;
    refreshIcons(wrapper);
    activateTab(tab);
    return tab;
}

function leaveTab() {
    if (activeTab?.kind === 'table') {
        activeTab.filterDraft = [...filterRows.children];
        if (!grid.hidden && databaseView === 'browse' && !byId('dbTablePreview').hidden) {
            activeTab.scrollLeft = grid.scrollLeft;
            activeTab.scrollTop = grid.scrollTop;
        }
        queryEditor.leave(activeTab);
    } else if (activeTab?.kind === 'schema') schemaDiagram.leave(activeTab);
    else if (activeTab) queryEditor.leave(activeTab);
}

function activateTab(tab, focus = false) {
    if (tab !== activeTab && databaseView !== 'idle') leaveTab();
    const same = activeTab === tab && databaseView !== 'idle';
    activeTab = tab;
    selected = tab.kind === 'table' ? tab : undefined;
    selectConnection(tab.connection);
    if (selected) {
        lastTable = tab;
        byId('dbBrowse').setAttribute('aria-labelledby', tab.trigger.id);
        showDatabaseView('browse');
        if (!same) {
            filterRows.replaceChildren(...(tab.filterDraft ?? []));
            setFiltersOpen(false);
            paintTable(tab);
            queryEditor.paint(tab);
        }
    } else if (tab.kind === 'schema') {
        lastDiagram = tab;
        byId('dbDiagram').setAttribute('aria-labelledby', tab.trigger.id);
        showDatabaseView('schema');
        if (!same) schemaDiagram.show(tab);
    } else {
        byId('dbQueryView').setAttribute('aria-labelledby', tab.trigger.id);
        showDatabaseView('query');
        if (!same) queryEditor.paint(tab);
    }
    syncInspector();
    if (selected?.rowsNeedRefresh && selected.mode !== 'columns' && !restoringUrl) {
        selected.rowsNeedRefresh = false;
        loadRows(selected.page);
    }
    if (focus) tab.trigger.focus();
    tab.trigger.scrollIntoView({block:'nearest', inline:'nearest'});
    writeDatabaseUrl();
}

async function closeWorkbenchTab(tab, trigger) {
    if (tab.savingCells || (tab.sql ?? tab).applying) return;
    if (tab.cellDraft?.size && !await decide('Discard the staged edits and close this table?', 'Discard and close', trigger)) return;
    if (!tab.savingCells) closeTab(tab);
}

function closeTab(tab) {
    const index = tabs.indexOf(tab);
    if (index < 0) return;
    const wasActive = activeTab === tab;
    tab.pending?.abort();
    tab.sql?.pending?.abort();
    tabs.splice(index, 1);
    if (tab.kind === 'table') updateTableTabTooltips();
    tab.element.remove();
    if (tab === lastTable) lastTable = tabs.findLast(item => item.kind === 'table');
    if (tab === lastDiagram) lastDiagram = tabs.findLast(item => item.kind === 'schema');
    byId('dbTabbar').hidden = !tabs.length && !connectionReady(currentConnection);
    syncTableViews();
    if (!wasActive) {
        if (!activeTab) showDatabaseView(databaseView);
        (activeTab?.trigger ?? tabs[0]?.trigger ?? byId('dbAddConnection')).focus();
        return;
    }
    if (tab.kind === 'schema') schemaDiagram.leave(tab);
    activeTab = selected = undefined;
    const nextTab = tabs[index] ?? tabs.at(-1);
    if (nextTab && databaseView !== 'idle') activateTab(nextTab, true);
    else {
        showConnection(profiles.get(currentConnection));
        writeDatabaseUrl();
        (nextTab?.trigger ?? byId('dbAddConnection')).focus();
    }
}

function selectTable(connection, schema, table, locationState) {
    const existing = tabs.find(tab => tab.kind === 'table' && tab.connection === connection && tab.table === table);
    if (existing) {
        activateTab(existing);
        if (locationState) {
            const {page, mode, sort, direction, selectedId} = locationState;
            const reload = page !== (existing.requestedPage ?? existing.page) || sort !== existing.sort || direction !== (existing.direction ?? 'asc');
            Object.assign(existing, {mode, sort, direction, selectedId});
            paintTable(existing);
            if (reload || existing.rowsNeedRefresh) {
                existing.rowsNeedRefresh = false;
                loadRows(page);
            }
        }
    } else {
        const page = locationState?.page ?? 1;
        addTab({kind:'table', title:table, connection, schema, table, page, ...locationState, columns:[], filters:[], widths:new Map(),
            sql:{connection, draft:tableSelect(table, connection), logs:[]}});
        loadRows(page);
    }
    if (!restoringUrl && matchMedia('(max-width: 720px)').matches) {
        sidebar.hidden = true;
        byId('toggleExplorer').setAttribute('aria-expanded', 'false');
        byId('toggleExplorer').focus();
    }
}

function sortedProfiles() {
    return [...profiles.values()].sort((a, b) => Number(pins.has(b.id)) - Number(pins.has(a.id))
        || a.schema.localeCompare(b.schema) || a.name.localeCompare(b.name));
}

function profileLabel({schema, name, driver, namespace}) {
    if (driver === 'pgsql') return schema + ' / ' + namespace + ' · ' + name;
    if (driver === 'sqlite') return schema + ' · ' + name;
    return schema === name ? schema : schema + ' · ' + name;
}

function renderConnectionPicker() {
    const options = sortedProfiles().map(profile => new Option(profileLabel(profile), profile.id));
    const placeholder = new Option('Choose a connection', '');
    placeholder.disabled = true;
    picker.replaceChildren(placeholder, ...options);
    picker.value = profiles.has(currentConnection) ? currentConnection : '';
    picker.closest('label').hidden = menuButton.hidden = !options.length;
    renderTableList();
}

function filterTables() {
    const term = findTable.value.trim().toLowerCase();
    let visible = 0;
    for (const link of tableList.children) {
        link.hidden = !link.dataset.table.toLowerCase().includes(term);
        if (!link.hidden) visible++;
    }
    const total = tableList.childElementCount;
    byId('dbTableCount').textContent = total ? (term ? visible + ' / ' + total : String(total)) : '';
    const profile = profiles.get(currentConnection);
    byId('dbRetryTables').hidden = !profile?.error;
    connectionStatus.textContent = profile?.error || (profile?.pending ? 'Loading tables…' :
        !profiles.size ? 'Add a MySQL, MariaDB, PostgreSQL or SQLite connection to get started.' :
        !profile || !profile.tables ? '' :
        !total ? 'No accessible tables.' : !visible ? 'No matching tables.' : '');
}

function renderTableList() {
    const profile = profiles.get(currentConnection);
    const tables = profile?.tables;
    const params = connectionParams(currentConnection);
    const linkScope = databaseUrl(params).search;
    if (renderedProfile !== profile || renderedTables !== tables || renderedLink !== linkScope) {
        const links = (tables ?? []).map(table => {
            const link = element('a');
            link.href = databaseUrl({...params, table});
            link.title = table;
            link.dataset.table = table;
            link.append(icon('table-2'), element('span', table));
            link.onclick = event => {
                if (event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                selectTable(profile.id, profile.schema, table);
            };
            return link;
        });
        tableList.replaceChildren(...links);
        refreshIcons(tableList);
        renderedProfile = profile;
        renderedTables = tables;
        renderedLink = linkScope;
    }
    for (const link of tableList.children) {
        if (selected?.connection === currentConnection && selected.table === link.dataset.table) link.setAttribute('aria-current', 'true');
        else link.removeAttribute('aria-current');
    }
    byId('dbTableHeader').hidden = !profile;
    menuButton.disabled = !profile;
    filterTables();
}

async function loadTables(profile, refresh = false) {
    if (!profile || (!refresh && (profile.pending || profile.tables || profile.error))) return;
    profile.pending?.abort();
    const {signal} = profile.pending = new AbortController();
    profile.error = '';
    if (profile.id === currentConnection) renderTableList();
    updateConnectionActions();
    try {
        const {tables,maria} = await query('tables', {connection:profile.id,engineInfo:'1'}, signal);
        if (!signal.aborted) Object.assign(profile,{tables,maria});
    } catch (error) {
        if (!signal.aborted) profile.error = error.message;
    } finally {
        if (!signal.aborted) {
            profile.pending = undefined;
            if (profiles.get(currentConnection) === profile) {
                renderTableList();
                updateConnectionActions();
                if (databaseView === 'idle') {
                    if (!profile.error && pageParams('database').get('view') === 'query') restoreDatabaseUrl();
                    else showConnection(profile, profile.error ? 'Connection unavailable. Retry from the sidebar.' : undefined);
                }
            }
        }
    }
}

function selectConnection(id) {
    if (currentConnection !== id) {
        connectionMenu.hidePopover();
        findTable.value = '';
        tableList.scrollTop = 0;
    }
    currentConnection = id;
    picker.value = profiles.has(id) ? id : '';
    renderTableList();
    loadTables(profiles.get(id));
    updateConnectionActions();
}

function clearConnectionTabs(id) {
    for (const tab of [...tabs]) {
        if (tab.kind === 'query' || tab.connection !== id) continue;
        if (tab.cellDraft?.size) tab.staleConnection = true;
        else closeTab(tab);
    }
}

function hasConnectionDrafts(id) {
    return tabs.some(tab => tab.connection === id && tab.cellDraft?.size);
}

function savePins() {
    try { localStorage.setItem(pinsKey, JSON.stringify([...pins])); }
    catch { /* Keep the current page's pin preferences. */ }
}

function startConnectionMenu() {
    const pin = byId('dbPinConnection');
    const edit = byId('dbEditConnection');
    const test = byId('dbTestConnection');
    const remove = byId('dbDeleteConnection');
    connectionMenu.addEventListener('beforetoggle', event => {
        if (event.newState !== 'open') return;
        const pinned = pins.has(currentConnection);
        pin.querySelector('span').textContent = pinned ? 'Unpin connection' : 'Pin connection';
        pin.setAttribute('aria-pressed', String(pinned));
        edit.hidden = test.hidden = remove.hidden = !currentConnection?.startsWith('saved-');
        const anchor = menuButton.getBoundingClientRect();
        connectionMenu.style.left = Math.max(8, Math.min(anchor.right - 170, innerWidth - 178)) + 'px';
        connectionMenu.style.top = anchor.bottom + 4 + 'px';
    });
    pin.onclick = () => {
        const id = currentConnection;
        if (!profiles.has(id)) return;
        if (pins.has(id)) pins.delete(id);
        else pins.add(id);
        savePins();
        renderConnectionPicker();
        const pinned = pins.has(id);
        pin.querySelector('span').textContent = pinned ? 'Unpin connection' : 'Pin connection';
        pin.setAttribute('aria-pressed', String(pinned));
    };
    edit.onclick = () => {
        const profile = profiles.get(currentConnection);
        connectionMenu.hidePopover();
        writeDatabaseUrl({...currentDatabaseParams(), action:'edit-connection'}, false, true);
        loadConnectionForm(profile);
    };
    test.onclick = async () => {
        const profile = profiles.get(currentConnection);
        connectionMenu.hidePopover();
        try {
            await query('testSaved', {connection:profile.id});
            notify(profile.name + ' connected successfully.');
        } catch (error) { fail(error); }
    };
    remove.onclick = async () => {
        const profile = profiles.get(currentConnection);
        connectionMenu.hidePopover();
        if (hasConnectionDrafts(profile.id)) return fail(new Error('Save or discard staged table edits before deleting this connection.'));
        if (!await decide('Delete the saved connection “' + profile.name + '”?', 'Delete connection', menuButton)) return;
        try {
            await query('delete', {connection:profile.id});
            catalogRequest?.abort();
            profile.pending?.abort();
            profiles.delete(profile.id);
            if (pins.delete(profile.id)) savePins();
            queryEditor.syncConnections(profile.id);
            clearConnectionTabs(profile.id);
            syncSchemaConnections();
            if (currentConnection === profile.id) {
                showConnection(sortedProfiles()[0]);
                writeDatabaseUrl();
            }
            renderConnectionPicker();
            (profiles.size ? picker : byId('dbAddConnection')).focus();
            notify('Connection deleted.');
        } catch (error) { fail(error); }
    };
}

function connectionFieldsFromUrl(value) {
    let url;
    try { url = new URL(value); } catch { /* Report the accepted format below. */ }
    if (url?.protocol === 'sqlite:') {
        const path = decodeURIComponent(value.slice(7));
        if (/^[\\/]|[?#:]|(?:^|\/)\.{0,2}(?:\/|$)/.test(path) || !/\.(?:sqlite3?|db3?)$/i.test(path)) {
            throw new Error('Use sqlite:data/site.sqlite with a workspace-relative path.');
        }
        return {driver:'sqlite', path};
    }
    const postgres = ['postgres:', 'postgresql:'].includes(url?.protocol);
    if (!url || (!postgres && !['mysql:', 'mariadb:'].includes(url.protocol))) {
        throw new Error('Use a MySQL, MariaDB, PostgreSQL or SQLite connection URL.');
    }
    if (url.search || url.hash) throw new Error('Remove query parameters and fragments from the connection URL.');
    if (!/^[a-z0-9][a-z0-9.-]{0,252}$/i.test(url.hostname) || url.port === '0' || !/^\/[^/]+$/.test(url.pathname)) {
        throw new Error('Include a valid host and one database name in the URL.');
    }
    let user, password, schema;
    try {
        user = decodeURIComponent(url.username);
        password = decodeURIComponent(url.password);
        schema = decodeURIComponent(url.pathname.slice(1));
    } catch {
        throw new Error('Check the percent-encoding in the connection URL.');
    }
    if (!user.trim() || !schema || schema.includes('/') || /[\u0000-\u001f\u007f]/.test(user + schema) || password.includes('\0')) {
        throw new Error('Include a valid username and database name in the URL.');
    }
    return {driver:postgres ? 'pgsql' : 'mysql', user, password, schema, host:url.hostname, port:url.port || (postgres ? '5432' : '3306')};
}

function startConnectionForm() {
    const dialog = byId('dbConnectionDialog');
    const form = byId('dbConnectionForm');
    const driver = byId('dbDriver');
    const details = form.querySelector('.dbConnectionDetails');
    const server = details.firstElementChild;
    const credentials = details.lastElementChild;
    function configure(engine) {
        driver.value = engine;
        const sqlite = engine === 'sqlite';
        byId('dbNewSqlite').hidden = !sqlite || databaseReadOnly || !!editing;
        byId('dbNewSqlite').open = false;
        const postgres = engine === 'pgsql';
        credentials.hidden = credentials.disabled = sqlite;
        details.classList.toggle('dbConnectionDetails', !sqlite);
        server.classList.toggle('databaseCredentials', sqlite);
        for (const field of ['schema','host','port','namespace','path']) {
            const input = form.elements.namedItem(field);
            input.disabled = input.parentElement.hidden = field === 'path' ? !sqlite : field === 'namespace' ? !postgres : sqlite;
        }
        form.elements.namedItem('port').value = postgres ? '5432' : '3306';
        form.elements.namedItem('password').value = '';
        connectionUrl.placeholder = sqlite ? 'sqlite:data/site.sqlite' :
            postgres ? 'postgresql://user@localhost/database' : 'mysql://user@localhost/database';
    }
    driver.onchange = () => configure(driver.value);
    const urlImport = byId('dbUrlImport');
    const connectionUrl = byId('dbConnectionUrl');
    const importUrl = byId('dbImportUrl');
    const hint = byId('dbPasswordHint');
    const feedback = byId('dbConnectionStatus');
    const initialize = byId('dbInitializeSqlite');
    const submitters = form.querySelectorAll('button[type=submit],#dbInitializeSqlite');
    let busy = false;
    let editing;
    function message(text, error = false) {
        feedback.classList.toggle('databaseError', error);
        feedback.textContent = text;
    }
    function open(connection) {
        if (dialog.hasAttribute('open') || busy) return;
        form.reset();
        message('');
        editing = connection ? {id:connection.id, revision:connection.revision} : undefined;
        byId('dbConnectionTitle').textContent = editing ? 'Edit connection' : 'Add connection';
        urlImport.hidden = !!editing;
        connectionUrl.removeAttribute('aria-invalid');
        hint.hidden = !editing;
        driver.disabled = !!editing;
        configure(connection?.driver || 'mysql');
        if (editing) {
            for (const field of ['name', 'schema', 'host', 'port', 'user', 'namespace', 'path']) {
                if (connection[field] !== undefined) form.elements.namedItem(field).value = connection[field];
            }
        }
        dialog.hidden = false;
        dialog.showModal();
    }
    function dismiss() {
        if (!dialog.hasAttribute('open')) return;
        form.reset();
        dialog.close();
        dialog.hidden = true;
    }
    function close() {
        dismiss();
        if (history.state?.databaseForm) history.back();
        else writeDatabaseUrl(currentDatabaseParams(), true);
    }
    function fillFromUrl() {
        if (busy || editing) return;
        try {
            const {driver:engine, ...fields} = connectionFieldsFromUrl(connectionUrl.value.trim());
            configure(engine);
            for (const [name, value] of Object.entries(fields)) form.elements.namedItem(name).value = value;
            const name = form.elements.namedItem('name');
            if (!name.value.trim()) name.value = fields.schema || fields.path.split('/').pop();
            connectionUrl.value = '';
            connectionUrl.removeAttribute('aria-invalid');
            message('Review the imported fields, then test or save the connection.');
            name.focus();
        } catch (error) {
            connectionUrl.setAttribute('aria-invalid', 'true');
            message(error.message, true);
            connectionUrl.focus();
        }
    }
    importUrl.onclick = fillFromUrl;
    connectionUrl.oninput = () => connectionUrl.removeAttribute('aria-invalid');
    connectionUrl.onkeydown = event => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        fillFromUrl();
    };
    byId('dbAddConnection').onclick = () => {
        writeDatabaseUrl({...currentDatabaseParams(), action:'add-connection'}, false, true);
        open();
    };
    for (const control of form.querySelectorAll('[data-close-connection]')) {
        control.onclick = () => { if (!busy) close(); };
    }
    dialog.oncancel = event => {
        event.preventDefault();
        if (!busy) close();
    };
    form.oninput = () => { if (!busy) message(''); };
    initialize.onclick = () => {
        if (driver.value==='sqlite' && !editing && form.reportValidity()) submit('createSqlite');
    };
    form.onsubmit = event => {
        event.preventDefault();
        submit(event.submitter?.value);
    };
    async function submit(choice) {
        if (busy) return;
        if (!editing && connectionUrl.value.trim()) {
            fillFromUrl();
            return;
        }
        const operation = choice==='createSqlite' ? 'createSqlite' : choice === 'save' ? (editing ? 'update' : 'save') : 'test';
        if (operation === 'update' && hasConnectionDrafts(editing.id)) {
            message('Save or discard staged table edits before changing this connection.', true);
            return;
        }
        const fields = Object.fromEntries(new FormData(form));
        if (driver.value !== 'mysql') fields.driver = driver.value;
        driver.disabled = true;
        if (editing) Object.assign(fields, {connection:editing.id, revision:editing.revision});
        busy = true;
        form.setAttribute('aria-busy', 'true');
        for (const button of submitters) button.disabled = true;
        const inputs = form.querySelectorAll('input');
        for (const input of inputs) input.readOnly = true;
        message(operation==='createSqlite' ? 'Creating an empty database…' : operation === 'test' ? 'Testing connection…' : 'Testing and saving…');
        try {
            const result = await query(operation, fields);
            if (operation==='createSqlite') {
                byId('dbNewSqlite').open = false;
                message('Empty database created. Save the connection to start using it.');
            } else if (operation === 'test') {
                message('Connection successful. The database is accessible.');
            } else {
                const profile = result.connection;
                const previous = profiles.get(profile.id);
                previous?.pending?.abort();
                profiles.set(profile.id, profile);
                if (editing) {
                    catalogRequest?.abort();
                    clearConnectionTabs(editing.id);
                }
                syncSchemaConnections();
                queryEditor.syncConnections(editing?.id);
                if (dialog.hasAttribute('open')) {
                    dismiss();
                    if (!editing || databaseView === 'idle') showConnection(profile);
                    else selectConnection(activeTab?.connection);
                    writeDatabaseUrl(currentDatabaseParams(), true);
                }
                renderConnectionPicker();
                picker.focus();
                if (!catalogLoaded) loadConnections();
            }
        } catch (error) {
            message(error.message, true);
        } finally {
            busy = false;
            form.removeAttribute('aria-busy');
            driver.disabled = !!editing;
            for (const input of inputs) input.readOnly = false;
            for (const button of submitters) button.disabled = false;
        }
    };
    return {open, dismiss};
}

async function loadConnections(refreshTables = false) {
    catalogRequest?.abort();
    const {signal} = catalogRequest = new AbortController();
    if (!profiles.size) {
        catalogError = '';
        if (databaseView === 'idle') showConnection(undefined);
        connectionStatus.textContent = 'Loading database connections…';
    }
    try {
        const {connections} = await query('connections', {}, signal);
        if (signal.aborted) return;
        if (!Array.isArray(connections)) throw new Error('The server returned an invalid response. Try refreshing.');
        catalogLoaded = true;
        catalogError = '';
        const before = new Map(profiles);
        profiles.clear();
        for (const profile of connections) {
            const previous = before.get(profile.id);
            if (previous?.schema === profile.schema && previous.driver === profile.driver && previous.namespace === profile.namespace) {
                for (const key of ['name','historyDays','reports','backups','isolatedReads','nativeReads']) previous[key] = profile[key];
                profiles.set(profile.id, previous);
            } else profiles.set(profile.id, profile);
        }
        for (const [id, previous] of before) {
            if (profiles.get(id) !== previous) {
                previous.pending?.abort();
                clearConnectionTabs(id);
            }
        }
        queryEditor.syncConnections();
        syncSchemaConnections();
        if (refreshTables && !profiles.has(currentConnection) && databaseView === 'idle') {
            showConnection(sortedProfiles()[0]);
            writeDatabaseUrl();
        }
        renderConnectionPicker();
        if (!refreshTables && !byId('dbConnectionDialog').hasAttribute('open')) restoreDatabaseUrl();
        if (refreshTables) loadTables(profiles.get(currentConnection), true);
    } catch (error) {
        if (!signal.aborted) {
            catalogError = error.message;
            if (!profiles.size && databaseView === 'idle') {
                catalogLoaded = false;
                showConnection(undefined);
            }
            connectionStatus.textContent = error.message;
        }
    }
}

function tableSelect(table, connection) {
    if (['pgsql','sqlite'].includes(profiles.get(connection)?.driver)) {
        return 'SELECT * FROM "' + table.replaceAll('"', '""') + '" LIMIT 25;';
    }
    return 'SELECT * FROM `' + table.replaceAll('`', '``') + '` LIMIT 25;';
}

function splitQueries(source) {
    // Match the doubled quote escapes supported by SelectQuery.
    const statements = [];
    let start = 0;
    let quote = '';
    for (let index = 0; index < source.length; index++) {
        const character = source[index];
        if (quote) {
            if (character !== quote) continue;
            if (source[index + 1] === quote) index++;
            else quote = '';
        } else if (character === "'" || character === '`' || character === '"') {
            quote = character;
        } else if (character === ';') {
            if (source.slice(start, index).trim()) statements.push(source.slice(start, index + 1).trim());
            start = index + 1;
        }
    }
    if (source.slice(start).trim()) statements.push(source.slice(start).trim());
    return statements;
}

function startQueryEditor(openTransfer) {
    const view = byId('dbQueryView');
    const form = byId('dbQueryForm');
    const input = byId('dbSql');
    const sqlEditor = startSqlEditor(input,id => profiles.get(id),query,executeStatements);
    const connection = byId('dbQueryConnection');
    const run = byId('dbRunQuery');
    const copySql = byId('dbCopySql');
    copySql.onclick = () => copyText(input.value, 'SQL copied.');
    const output = byId('dbQueryGrid');
    const feedback = byId('dbQueryStatus');
    const results = byId('dbQueryResults');
    const resultTabs = byId('dbQueryResultTabs');
    const resultPanel = byId('dbQueryResultPanel');
    const progress = byId('dbQueryProgress');
    const progressText = byId('dbQueryProgressText');
    const stop = byId('dbStopQueries');
    const review = byId('dbQueryReview');
    const batchBar = byId('dbQueryBatchBar');
    const batchStatus = byId('dbQueryBatchStatus');
    const reviewBatch = byId('dbReviewQueryBatch');
    const batchDialog = byId('dbQueryBatchDialog');
    const batchEntries = byId('dbQueryBatchEntries');
    const batchFeedback = byId('dbQueryBatchFeedback');
    const apply = byId('dbApplyQueryBatch');
    const closeBatch = byId('dbCloseQueryBatch');
    let reviewedBatch;
    const proposed = byId('dbToggleProposed');
    const inlineEditor = byId('dbTableQueryEditor');
    const inlineResults = byId('dbTableQueryResults');
    const preview = byId('dbTablePreview');
    const editorToggle = byId('dbTableSqlToggle');
    const showRows = byId('dbShowTableRows');
    const viewport = byId('dbConsoleBody');
    const panel = byId('dbConsole');
    const connectionField = byId('dbQueryConnectionField');
    const consoleToggle = byId('dbConsoleToggle');
    const grip = byId('dbConsoleGrip');
    const clear = byId('dbConsoleClear');
    const consoleLog = byId('dbConsoleLog');
    const consoleEmpty = byId('dbConsoleEmpty');
    const log = consoleLog.tBodies[0];
    let connections = new Map();
    let historyHeight = 160;

    const queryState = tab => tab?.kind === 'query' ? tab : tab?.sql;
    const currentQuery = () => queryState(activeTab);
    const design = byId('dbDesign');
    const explain = byId('dbExplain');
    const selection = byId('dbRunSelection');
    let chartResult;
    const workbench = startWorkbench({query,timings,openTransfer,reload:profile=>loadTables(profile,true),readonly:databaseReadOnly,profiles,profileLabel,reuse,
        table:()=>selected?.connection===currentConnection ? selected.table : undefined});
    byId('dbAdmin').onclick = () => workbench(currentConnection,'activity');
    byId('dbLibrary').onclick = () => workbench(currentConnection,'library');
    byId('dbBookmark').onclick = () => workbench(currentQuery().connection,'save',{sql:highlighted() || input.value});
    byId('dbExportAll').onclick = ()=>workbench(currentQuery().connection,'chart',{...chartResult,exporting:true});
    byId('dbChart').onclick = () => workbench(currentQuery().connection,'chart',chartResult);
    const showResults = startResultTools(() => paintResult(currentQuery()));
    const showPlan = startPlan(query,bindings);
    function reuse(id, draft, execute = false) {
        if (!connectionReady(id)) return notify('Refresh the original connection before opening this query.', true);
        openQueryTab(id, ++nextQueryName, draft);
        sqlEditor.focus();
        if (execute) form.requestSubmit();
        return currentQuery();
    }
    const build = startDesigner(query, showPlan, reuse);
    const highlighted = () => input.value.slice(input.selectionStart, input.selectionEnd).trim();
    function updateTools() {
        const profile = profiles.get(currentQuery()?.connection);
        design.disabled = run.disabled || !profile?.tables?.length;
        explain.disabled = run.disabled || !input.value.trim();
        selection.disabled = run.disabled || !highlighted();
        byId('dbBookmark').hidden = databaseReadOnly;
        byId('dbBookmark').disabled = run.disabled || !input.value.trim();
    }
    design.onclick = () => build(profiles.get(currentQuery().connection),currentQuery(),activeTab.table);
    explain.onclick = () => showPlan(profiles.get(currentQuery().connection),highlighted() || input.value.trim());
    input.addEventListener('selectionchange', updateTools);
    input.addEventListener('select', updateTools);
    selection.onclick = () => executeStatements(true);
    function newQuery() {
        const source = activeTab;
        const preferred = source?.connection ?? currentConnection;
        const id = connections.has(preferred) ? preferred : connections.keys().next().value ?? '';
        if (!connectionReady(id)) return;
        const draft = source?.kind === 'table' ? tableSelect(source.table, source.connection) : '';
        openQueryTab(id, ++nextQueryName, draft);
        sqlEditor.focus();
    }
    byId('dbNewQuery').onclick = newQuery;

    function setConsole(open) {
        panel.hidden = !open;
        consoleToggle.setAttribute('aria-expanded', String(open));
        if (open) sizeConsole(historyHeight);
    }
    consoleToggle.onclick = () => {
        const state = currentQuery();
        if (state) setConsole(state.historyOpen = panel.hidden);
    };
    byId('dbConsoleClose').onclick = () => {
        const state = currentQuery();
        if (state) state.historyOpen = false;
        setConsole(false);
        consoleToggle.focus();
    };
    clear.onclick = () => {
        const tab = currentQuery();
        if (tab) tab.logs = [];
        paintConsole(tab);
    };
    function sizeConsole(height) {
        const max = Math.min(400, Math.round(innerHeight * .4));
        const min = Math.min(80, max);
        const value = Math.max(min, Math.min(max, Math.round(height)));
        viewport.style.setProperty('--database-console-height', value + 'px');
        grip.setAttribute('aria-valuemin', String(min));
        grip.setAttribute('aria-valuemax', String(max));
        grip.setAttribute('aria-valuenow', String(value));
        return value;
    }
    addEventListener('resize', () => {
        if (!panel.hidden) sizeConsole(historyHeight);
    });
    grip.onpointerdown = event => {
        if (event.button !== 0) return;
        event.preventDefault();
        const start = event.clientY;
        const height = viewport.getBoundingClientRect().height;
        grip.setPointerCapture(event.pointerId);
        grip.onpointermove = move => { historyHeight = sizeConsole(height + start - move.clientY); };
        grip.onlostpointercapture = () => { grip.onpointermove = null; };
    };
    grip.onkeydown = event => {
        if (!['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const height = viewport.getBoundingClientRect().height;
        historyHeight = sizeConsole(({Home:80, End:400, ArrowUp:height + 16, ArrowDown:height - 16})[event.key]);
    };
    function paintConsole(tab) {
        log.replaceChildren();
        for (const entry of tab?.logs ?? []) {
            const row = log.insertRow();
            for (const text of entry.values) row.insertCell().textContent = text;
            const action = row.insertCell();
            if (entry.sql) {
                const reopen = element('button', 'Open');
                reopen.type = 'button';
                reopen.className = 'compactButton';
                reopen.title = 'Open in new query tab';
                reopen.onclick = () => reuse(entry.connection,entry.sql);
                action.append(reopen);
            }
        }
        consoleLog.hidden = !log.rows.length;
        consoleEmpty.hidden = !!log.rows.length;
        clear.disabled = !log.rows.length;
        byId('dbConsoleCount').textContent = String(log.rows.length);
    }
    function report(tab, queryText, state, details) {
        tab.logs.unshift({values:[new Date().toLocaleTimeString(), state, queryText, details],
            sql:queryText === 'SQL transaction' ? null : queryText, connection:tab.connection});
        if (tab.logs.length > 30) tab.logs.pop();
        tab.historyOpen = true;
        if (tab === currentQuery() && !consoleToggle.hidden) {
            paintConsole(tab);
            setConsole(true);
        }
    }
    function setFeedback(message, error = false) {
        feedback.textContent = message;
        feedback.hidden = !message;
        feedback.classList.toggle('databaseError', error);
    }
    function rememberResultScroll(tab) {
        const current = tab.outputs?.[tab.outputIndex];
        if (current && !output.hidden) {
            current.scrollLeft = output.scrollLeft;
            current.scrollTop = output.scrollTop;
        }
    }
    function paintReview(tab) {
        const pending = pendingWrites(tab);
        batchBar.hidden = tab.pending || (!pending.length && !tab.batchStatus);
        batchStatus.textContent = tab.batchStatus || `${pending.length} ${pending.length === 1 ? 'write' : 'writes'} pending`;
        reviewBatch.hidden = !pending.length;
        reviewBatch.disabled = !canReview(tab);
        const entry = tab.outputs?.[tab.outputIndex];
        review.hidden = !entry?.result?.preview;
        if (review.hidden) return;
        byId('dbQueryReviewSql').textContent = entry.sql;
        const edited = tab.draft !== tab.executedDraft;
        proposed.hidden = !entry.result.proposedRows;
        proposed.setAttribute('aria-pressed', String(!!entry.showProposed));
        byId('dbQueryReviewHint').textContent = edited ? 'Run the edited SQL to create a new preview.'
            : entry.result.action === 'INSERT' || entry.showProposed ? 'Proposed values. The database resolves defaults and constraints on apply.'
            : 'Current values in the reviewed rows. The preview covers direct changes to this table.';
    }
    const pendingWrites = tab => (tab.outputs ?? []).filter(entry => entry.result?.preview);
    const canReview = tab => !tab.pending && !tab.applying && tab.draft === tab.executedDraft
        && connectionReady(tab.connection) && !(tab.outputs ?? []).some(entry => entry.write && !entry.result && !entry.applied);

    reviewBatch.onclick = () => {
        const tab = currentQuery();
        if (!tab || !canReview(tab)) return;
        const entries = pendingWrites(tab);
        if (!entries.length) return;
        reviewedBatch = {tab, entries};
        batchEntries.replaceChildren(...entries.map(entry => {
            const {result} = entry;
            const details = element('details');
            const rowCount = result.count + (result.count === 1 ? ' row' : ' rows');
            const number = tab.outputs.indexOf(entry) + 1;
            details.append(element('summary', `Statement ${number} · ${result.action} ${result.table} · ${rowCount}`), element('pre', entry.sql));
            details.addEventListener('toggle', () => {
                if (!details.open) return;
                for (const [label, rows] of [
                    [result.action === 'INSERT' ? 'Proposed values' : 'Current rows', result.rows],
                    ['Proposed values', result.proposedRows],
                ]) {
                    if (!rows) continue;
                    const grid = element('div');
                    grid.className = 'dbGrid';
                    grid.tabIndex = 0;
                    details.append(grid);
                    renderGrid({...result, rows}, {table:label, widths:new Map()}, 0, grid);
                    grid.querySelector('table').createCaption().textContent = label;
                }
            }, {once:true});
            return details;
        }));
        batchEntries.firstElementChild.open = true;
        batchFeedback.textContent = '';
        apply.disabled = false;
        batchDialog.showModal();
    };
    closeBatch.onclick = () => batchDialog.close();
    batchDialog.oncancel = event => {
        if (reviewedBatch?.tab.applying) event.preventDefault();
    };
    batchDialog.onclose = () => {
        reviewedBatch = undefined;
        batchEntries.replaceChildren();
    };
    proposed.onclick = () => {
        const tab = currentQuery();
        const entry = tab.outputs[tab.outputIndex];
        rememberResultScroll(tab);
        entry.showProposed = !entry.showProposed;
        paintResult(tab);
    };
    const cancel = byId('dbCancelQuery');
    const handle = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('');
    cancel.onclick = async () => {
        const tab = currentQuery();
        if (!tab?.pending || !tab.runId) return;
        tab.stopRequested = true;
        cancel.disabled = true;
        const runId = tab.runId;
        progressText.textContent = 'Requesting cancellation…';
        try {
            const response = await query('cancelQuery',{connection:tab.connection,runId});
            if (tab===currentQuery() && tab.runId===runId) progressText.textContent = response.message;
        } catch (error) { notify(error.message,true); }
        finally { if (tab.runId===runId) cancel.disabled = false; }
    };
    function paintProgress(tab) {
        progress.hidden = !tab.pending || (!tab.runId && tab.outputs.length<2);
        stop.hidden = !tab.outputs || tab.outputs.length<2;
        cancel.hidden = !tab.runId;
        cancel.disabled = false;
        if (progress.hidden) return;
        const sqlite = profiles.get(tab.connection)?.driver==='sqlite';
        progressText.textContent = `Statement ${tab.runningIndex + 1} of ${tab.outputs.length}`+
            (sqlite && profiles.get(tab.connection).nativeReads?' · Native SQLite cancellation':sqlite && !profiles.get(tab.connection).isolatedReads?' · Stops at scan checkpoints':' · Cancellation requires another server worker');
        stop.disabled = tab.stopRequested;
        stop.textContent = tab.stopRequested ? 'Stopping…' : 'Stop after current';
    }
    stop.onclick = () => {
        const tab = currentQuery();
        if (!tab?.pending) return;
        tab.stopRequested = true;
        paintProgress(tab);
    };
    async function turnPage(direction) {
        const tab = currentQuery();
        const entry = tab?.outputs?.[tab.outputIndex];
        if (!entry || tab.pending || entry.write) return;
        const page = (entry.page || 0)+direction;
        const {signal} = tab.pending = new AbortController();
        tab.runningIndex = tab.outputIndex;
        tab.runId = handle();
        tab.stopRequested = false;
        paintResult(tab);
        try {
            const result = await query('query',{connection:tab.connection,sql:entry.sql,queryPage:page,seconds:entry.seconds,parameters:entry.parameters,runId:tab.runId},signal);
            if (signal.aborted) return;
            Object.assign(entry,{page,result,filter:null,scrollTop:0,summary:result.rows.length+' rows shown'+
                (!result.ordered?' · Use ORDER BY for stable pages':'')});
        } catch (error) { if (!signal.aborted) notify(error.message,true); }
        finally {
            if (!signal.aborted) {
                tab.pending = tab.runId = undefined;
                paintResult(tab);
            }
        }
    }
    byId('dbPageBack').onclick = () => turnPage(-1);
    byId('dbPageNext').onclick = () => turnPage(1);
    function paintResult(tab) {
        if (tab !== currentQuery() || databaseView === 'idle') return;
        const entries = tab.outputs ?? [];
        const current = entries[tab.outputIndex];
        resultTabs.hidden = entries.length < 2;
        resultPanel.setAttribute('role', resultTabs.hidden ? 'group' : 'tabpanel');
        if (resultTabs.hidden) resultPanel.removeAttribute('aria-labelledby');
        else resultPanel.setAttribute('aria-labelledby', 'db-result-tab-' + tab.outputIndex);
        const focused = document.activeElement?.closest('#dbQueryResultTabs button')?.id;
        resultTabs.replaceChildren(...entries.map((entry, index) => {
            const trigger = element('button', 'Result ' + (index + 1));
            trigger.type = 'button';
            trigger.id = 'db-result-tab-' + index;
            trigger.title = entry.sql;
            trigger.setAttribute('role', 'tab');
            trigger.setAttribute('aria-controls', resultPanel.id);
            trigger.setAttribute('aria-selected', String(index === tab.outputIndex));
            trigger.tabIndex = index === tab.outputIndex ? 0 : -1;
            trigger.onclick = () => {
                rememberResultScroll(tab);
                tab.outputIndex = index;
                paintResult(tab);
                resultTabs.children[index].focus();
            };
            trigger.onkeydown = event => {
                const next = {ArrowLeft:(index + entries.length - 1) % entries.length,
                    ArrowRight:(index + 1) % entries.length, Home:0, End:entries.length - 1}[event.key];
                if (next === undefined) return;
                event.preventDefault();
                resultTabs.children[next].click();
            };
            return trigger;
        }));
        if (focused) byId(focused)?.focus();
        const visible = showResults(current);
        byId('dbQueryPages').hidden = !visible || current.write || (!current.page && !current.result.hasMore);
        byId('dbPageBack').disabled = !!tab.pending || !current?.page;
        byId('dbPageNext').disabled = !!tab.pending || !current?.result?.hasMore;
        byId('dbPageLabel').textContent = 'Page '+((current?.page || 0)+1);
        chartResult = visible && !current.write ? {sql:current.sql,result:visible,filtered:!!current.filter,parameters:current.parameters,seconds:current.seconds} : null;
        if (visible) {
            const data = current.showProposed ? {...visible, rows:visible.proposedRows} : visible;
            renderGrid(data, {table:'Query results', widths:current.widths}, current.scrollLeft ?? 0, output);
            output.scrollTop = current.scrollTop ?? 0;
        } else {
            output.replaceChildren();
            output.hidden = true;
        }
        run.disabled = !!tab.pending || !!tab.applying || !connectionReady(tab.connection);
        updateTools();
        connection.disabled = activeTab.kind === 'table' || !!tab.applying;
        paintProgress(tab);
        paintReview(tab);
        const summary = current?.filter ? visible.rows.length + ' of ' + current.result.rows.length +
            ' rows · Filtered by ' + visible.columns[current.filter.index].name : current?.summary;
        setFeedback(tab.error || current?.error || summary || (tab.pending ? 'Running statement…' : ''), !!(tab.error || current?.error));
    }
    apply.onclick = async () => {
        if (!reviewedBatch) return;
        const {tab, entries} = reviewedBatch;
        if (tab !== currentQuery() || !canReview(tab) || entries.some(entry => !entry.result?.preview)) {
            batchFeedback.textContent = 'Run the SQL again to refresh the review.';
            apply.disabled = true;
            return;
        }
        tab.applying = apply.disabled = closeBatch.disabled = true;
        batchFeedback.textContent = 'Applying transaction…';
        paintResult(tab);
        try {
            const writes = entries.map(entry => ({sql:entry.sql, preview:entry.result.preview}));
            const {results} = await query('queryApplyBatch', {connection:tab.connection, writes:JSON.stringify(writes)});
            for (const [index, entry] of entries.entries()) {
                const {count} = results[index];
                entry.summary = count + (count === 1 ? ' row applied' : ' rows applied');
                entry.applied = true;
                entry.result = undefined;
                report(tab, entry.sql, 'Applied', entry.summary);
            }
            tab.batchStatus = 'Transaction committed.';
            for (const table of tabs) {
                if (table.kind === 'table' && table.connection === tab.connection && results.some(result => result.table === table.table)) {
                    table.rowsNeedRefresh = true;
                }
            }
            batchDialog.close();
        } catch (error) {
            for (const entry of entries) delete entry.result.preview;
            tab.batchStatus = error.status && error.status < 500 ? error.message : error.message + ' Check the database before retrying.';
            batchFeedback.textContent = tab.batchStatus;
            report(tab, 'SQL transaction', 'Error', tab.batchStatus);
        } finally {
            tab.applying = closeBatch.disabled = false;
            paintResult(tab);
        }
    };
    function resetOutput(tab) {
        tab.pending?.abort();
        tab.pending = tab.outputs = undefined;
        tab.error = tab.batchStatus = '';
    }
    function paintConnections(tab) {
        const options = [...connections].map(([id, label]) => new Option(label, id));
        if (!connections.has(tab.connection)) {
            options.unshift(new Option(tab.connection ? 'Connection unavailable' : 'Choose a connection', tab.connection));
        }
        connection.replaceChildren(...options);
        connection.value = tab.connection;
    }
    function paintLayout(owner) {
        const inline = owner.kind === 'table';
        const tableMode = inline && owner.mode === 'columns';
        const queryResults = inline && !tableMode && !!owner.sql.showResults;
        inlineEditor.hidden = !inline || tableMode || !!owner.editorCollapsed;
        inlineResults.hidden = !queryResults;
        preview.hidden = queryResults;
        editorToggle.hidden = !inline || tableMode;
        editorToggle.setAttribute('aria-expanded', String(!inlineEditor.hidden));
        showRows.hidden = !queryResults;
        run.hidden = inline && inlineEditor.hidden;
        copySql.hidden = run.hidden;
        consoleToggle.hidden = tableMode;
        connectionField.hidden = connection.disabled = inline;
        setConsole(!tableMode && !!queryState(owner).historyOpen);
        byId('dbResultsTools').hidden = !inline || tableMode || queryResults || !owner.result || !!owner.error;
    }
    function paint(owner) {
        const tab = queryState(owner);
        const inline = owner.kind === 'table';
        if (inline) {
            inlineEditor.append(form);
            inlineResults.append(results);
        } else view.append(form, results);
        input.value = tab.draft;
        sqlEditor.show(tab);
        paintConnections(tab);
        paintLayout(owner);
        paintResult(tab);
        paintConsole(tab);
    }
    function leave(owner) {
        const tab = queryState(owner);
        tab.draft = input.value;
        if (!output.hidden && (databaseView === 'query' || !inlineResults.hidden)) {
            rememberResultScroll(tab);
        }
    }
    function showPreview() {
        if (!activeTab?.sql) return;
        leave(activeTab);
        activeTab.sql.showResults = false;
        paintLayout(activeTab);
        if (activeTab.rowsNeedRefresh) {
            activeTab.rowsNeedRefresh = false;
            loadRows(activeTab.page);
        }
    }
    showRows.onclick = () => {
        showPreview();
        (inlineEditor.hidden ? byId('dbRowsMode') : sqlEditor).focus();
    };
    editorToggle.onclick = () => {
        activeTab.editorCollapsed = !activeTab.editorCollapsed;
        paintLayout(activeTab);
    };
    connection.onchange = () => {
        const tab = currentQuery();
        if (!tab || connection.disabled || tab.applying) return;
        tab.connection = connection.value;
        sqlEditor.show(tab);
        selectConnection(tab.connection);
        resetOutput(tab);
        paintResult(tab);
        writeDatabaseUrl();
    };
    input.oninput = () => {
        const tab = currentQuery();
        tab.draft = input.value;
        updateTools();
        paintReview(tab);
    };
    input.onkeydown = event => {
        if (event.key !== 'Enter' || !(event.ctrlKey || event.metaKey)) return;
        event.preventDefault();
        if (event.shiftKey) executeStatements(true);
        else if (!run.disabled) form.requestSubmit();
    };
    form.onsubmit = event => {
        event.preventDefault();
        executeStatements(false);
    };
    async function bindings(statements) {
        const names = new Set();
        for (const sql of statements) {
            const text = sql.replace(/'(?:''|[^'])*'|"(?:""|[^"])*"|`(?:``|[^`])*`/g,'');
            for (const [,name] of text.matchAll(/:([a-zA-Z_][a-zA-Z_0-9]*)/g)) names.add(name);
        }
        if (!names.size) return '{}';
        const dialog = byId('dbParameters');
        const controls = byId('dbBindings');
        controls.replaceChildren();
        const inputs = [...names].map(name=>[name,field(controls,':'+name,'text')]);
        return new Promise(resolve=>{
            byId('dbDismissParameters').onclick = ()=>dialog.close('cancel');
            byId('dbSubmitParameters').onclick = ()=>dialog.close('run');
            dialog.returnValue = '';
            dialog.onclose = () => {
                resolve(dialog.returnValue==='run'?JSON.stringify(Object.fromEntries(inputs.map(([name,input])=>[name,input.value]))):null);
                controls.replaceChildren();
            };
            dialog.showModal();
        });
    }
    async function executeStatements(selectionOnly) {
        const tab = currentQuery();
        if (!tab || run.disabled || !connections.has(tab.connection)) return;
        tab.draft = input.value;
        if (selectionOnly && !highlighted()) return;
        const statements = splitQueries(selectionOnly ? highlighted() : tab.draft);
        const parameters = await bindings(statements);
        if (!parameters || tab!==currentQuery() || tab.pending) return;
        if (activeTab.kind === 'table') {
            tab.showResults = true;
            paintLayout(activeTab);
        }
        resetOutput(tab);
        if (!statements.length) {
            tab.error = 'Enter a SQL statement.';
            paintResult(tab);
            sqlEditor.focus();
            return;
        }
        const {signal} = tab.pending = new AbortController();
        const connectionId = tab.connection;
        const seconds = byId('dbSeconds').value;
        tab.executedDraft = tab.draft;
        tab.outputs = statements.map(sql => ({sql, write:/^(INSERT|UPDATE|DELETE)\b/i.test(sql), widths:new Map()}));
        tab.outputIndex = 0;
        tab.runningIndex = 0;
        tab.stopRequested = false;
        paintResult(tab);
        try {
            for (const [index, entry] of tab.outputs.entries()) {
                if (tab.stopRequested) {
                    entry.summary = 'Skipped.';
                    continue;
                }
                tab.runningIndex = index;
                tab.runId = entry.write ? '' : handle();
                if (tab === currentQuery()) paintProgress(tab);
                const start = performance.now();
                try {
                    const {write} = entry;
                    if (write && databaseReadOnly) throw new Error('This project is read-only.');
                    const result = await query(write ? 'queryPreview' : 'query', {connection:connectionId, sql:entry.sql, seconds,parameters,runId:tab.runId}, signal);
                    entry.seconds = seconds;
                    entry.parameters = parameters;
                    if (signal.aborted) return;
                    entry.result = result;
                    const count = result.rows.length;
                    const label = write ? (count === 1 ? ' row to review' : ' rows to review') : (count === 1 ? ' row shown' : ' rows shown');
                    entry.summary = count + label + (result.hasMore ? ' · Result limit reached' : '')
                        + ' · ' + Math.round(performance.now() - start) + ' ms'
                        + (result.previewOnly ? ' · Export unavailable for preview cells. Use Export all pages for full values.' : '');
                    report(tab, entry.sql, write ? 'Preview' : 'Complete', entry.summary);
                } catch (error) {
                    if (signal.aborted) return;
                    entry.error = error.message;
                    report(tab, entry.sql, 'Error', entry.error);
                }
                if (tab.outputIndex === index) paintResult(tab);
            }
        } finally {
            if (!signal.aborted) {
                if (tab === currentQuery()) rememberResultScroll(tab);
                tab.pending = tab.runId = undefined;
                paintResult(tab);
            }
        }
    }
    function syncConnections(changedId) {
        const before = connections;
        connections = new Map(sortedProfiles().map(profile => [profile.id, profileLabel(profile)]));
        for (const tab of tabs) {
            const state = queryState(tab);
            if (!state || state.applying) continue;
            if (tab.connection === changedId || (before.has(tab.connection) && !connections.has(tab.connection))) resetOutput(state);
        }
        const tab = currentQuery();
        if (tab) {
            paintConnections(tab);
            run.disabled = !!tab.pending || !!tab.applying || !connectionReady(tab.connection);
            updateTools();
            if (tab.connection === changedId || !connections.has(tab.connection)) paintResult(tab);
        }
    }
    function hideControls() {
        connectionField.hidden = connection.disabled = showRows.hidden = run.hidden = consoleToggle.hidden = true;
        copySql.hidden = true;
        setConsole(false);
    }
    syncConnections();
    return {focus:sqlEditor.focus, paint, leave, paintLayout, showPreview, syncConnections, resetOutput, hideControls};
}

function syncSchemaConnections() {
    const options = sortedProfiles().map(profile => ({id:profile.id, label:profileLabel(profile)}));
    updateConnectionActions();
    schemaDiagram.syncConnections(options);
}

function syncInspector() {
    const profile = profiles.get(activeTab?.connection);
    if (profile && databaseView === 'browse' && selected?.mode === 'columns') {
        tableInspector.show(profile, selected.table);
    } else if (profile && databaseView === 'schema' && activeTab.entity) {
        tableInspector.show(profile, activeTab.entity, true);
    } else tableInspector.hide();
    if (databaseView === 'schema') schemaDiagram.highlight(activeTab.entity);
}

function inspectEntity(entity) {
    if (databaseView !== 'schema') return;
    const previous = activeTab.entity;
    activeTab.entity = entity;
    syncInspector();
    if (!entity) schemaDiagram.focusDetails(previous);
    writeDatabaseUrl();
}

function openSchema(connection, entity) {
    const profile = profiles.get(connection);
    if (!profile) return;
    const tab = tabs.find(item => item.kind === 'schema' && item.connection === connection);
    if (tab) {
        if (restoringUrl) tab.entity = entity;
        activateTab(tab);
    } else addTab({kind:'schema', title:profile.schema + ' ER', connection, search:'', zoom:1, entity});
}

function openQueryTab(connection, number, draft = '') {
    nextQueryName = Math.max(nextQueryName, number);
    const tab = tabs.find(item => item.kind === 'query' && item.number === number);
    if (!tab) {
        addTab({kind:'query', title:'Query ' + number, number, connection, draft, logs:[]});
        return;
    }
    const changedConnection = tab.connection !== connection;
    if (changedConnection) {
        tab.connection = connection;
        queryEditor.resetOutput(tab);
    }
    activateTab(tab);
    if (changedConnection) queryEditor.paint(tab);
}

async function loadConnectionForm(profile) {
    editRequest?.abort();
    const {signal} = editRequest = new AbortController();
    try {
        const {connection} = await query('connection', {connection:profile.id}, signal);
        if (!signal.aborted) connectionForm.open(connection);
    } catch (error) {
        if (!signal.aborted) {
            fail(error);
            writeDatabaseUrl(currentDatabaseParams(), true);
        }
    }
}

function restoreDatabaseUrl() {
    editRequest?.abort();
    const params = pageParams('database');
    const db = params.get('db');
    const connection = params.get('connection');
    const matches = [...profiles.values()].filter(profile => profile.schema === db);
    const profile = connection ? matches.find(item => item.id === connection) : matches.length === 1 ? matches[0] : undefined;
    const action = params.get('action');
    const view = params.get('view');
    const table = params.get('table');
    const page = params.get('page') ?? '';
    restoringUrl = true;
    try {
        connectionForm.dismiss();
        rowEditor.dismiss();
        if (db && !profile) {
            showConnection(undefined, matches.length > 1 && !connection
                ? 'Multiple connections use this database name. Choose one in the sidebar.'
                : 'This database connection is unavailable.');
            return;
        }
        const rowAction = rowActions.includes(action);
        const id = params.get('id') ?? undefined;
        if ((rowAction && (!table || !profile || (action !== 'insert' && id === undefined)))
            || (action && !rowAction && !['add-connection', 'edit-connection'].includes(action))) {
            showConnection(profile, 'This database action or row link is unavailable.');
            return;
        }
        if (table && profile) {
            selectTable(profile.id, db, table, {
                page:/^[1-9]\d{0,3}$/.test(page) && Number(page) <= 4001 ? Number(page) : 1,
                mode:!rowAction && view === 'columns' ? 'columns' : 'rows',
                selectedId:id,
                sort:params.get('sort') || undefined,
                direction:params.get('sort') && params.get('dir') === 'desc' ? 'desc' : 'asc'
            });
        } else if (profile && view === 'schema') openSchema(profile.id, params.get('entity') || undefined);
        else if (view === 'query' && profile && connectionReady(profile.id)) {
            const number = params.get('query') ?? '';
            openQueryTab(profile.id, /^[1-9]\d{0,5}$/.test(number) ? Number(number) : 1);
        } else if (view === 'query' && profile) {
            showConnection(profile, profile.error ? 'Connection unavailable. Retry from the sidebar.' : 'Connecting to ' + profile.schema + '…');
        } else showConnection(profile ?? sortedProfiles()[0]);

        if (rowAction) rowEditor.show(selected, action, action === 'insert' ? undefined : id);
        if (action === 'add-connection') connectionForm.open();
        if (action === 'edit-connection') {
            if (profile?.id.startsWith('saved-')) loadConnectionForm(profile);
            else showConnection(profile, 'This connection cannot be edited here.');
        }
    } finally {
        restoringUrl = false;
    }
}

function startDatabaseObjects() {
    const dialog = byId('dbObjectsDialog');
    const toggle = byId('dbObjectsToggle');
    const close = byId('dbObjectsClose');
    const picker = byId('dbObjectPicker');
    const detail = byId('dbObjectDetail');
    const status = byId('dbObjectStatus');
    const kinds = {trigger:'Triggers', event:'Events', procedure:'Procedures'};
    let profile, objects, pending, busy;

    function message(text, error = false) {
        status.textContent = text;
        status.classList.toggle('databaseError', error);
    }
    function control(text, callback, style = '') {
        const button = element('button', text);
        button.type = 'button';
        button.className = 'compactButton ' + style;
        button.onclick = callback;
        return button;
    }
    async function editDefinition(object) {
        pending?.abort();
        const {signal} = pending = new AbortController();
        const {kind, name} = object;
        const requestDefinition = (action, fields = {}, signal) => query('objectChange', {
            connection:profile.id, kind, name, action, ...fields
        }, signal);
        message('Loading SQL definition…');
        try {
            const source = await requestDefinition('editDefinition', {}, signal);
            if (signal.aborted) return;
            dialog.dataset.editingDefinition = '';
            picker.disabled = true;
            const area = element('section');
            area.className = 'dbComparison';
            const current = element('section');
            const proposed = element('section');
            const oldSql = element('pre', source.current);
            oldSql.tabIndex = 0;
            oldSql.setAttribute('aria-label', 'Current definition');
            current.append(element('h4', 'Current definition'), oldSql);
            area.append(current, proposed);
            const heading = element('h3', 'Edit SQL · ' + name);
            const actions = element('div');
            actions.className = 'toolbar';
            const back = control('Cancel', () => {
                delete dialog.dataset.editingDefinition;
                picker.disabled = false;
                render(object);
                message('');
                detail.querySelector('[data-edit-definition]')?.focus();
            });
            detail.replaceChildren(heading, area, actions);
            let draft = source.body;
            function edit() {
                const input = element('textarea');
                input.value = draft;
                input.rows = 14;
                input.spellcheck = false;
                input.setAttribute('aria-label', 'Proposed SQL body');
                proposed.replaceChildren(element('h4', 'Proposed SQL body'), input);
                const review = control('Review changes', async () => {
                    draft = input.value;
                    review.disabled = input.readOnly = true;
                    message('Preparing SQL comparison…');
                    try {
                        const result = await requestDefinition('previewDefinition', {revision:source.revision, definition:draft}, signal);
                        if (signal.aborted || !input.isConnected) return;
                        compare(result);
                    } catch (error) {
                        if (!signal.aborted && input.isConnected) message(error.message, true);
                    } finally {
                        review.disabled = draft.trim() === source.body.trim();
                        input.readOnly = false;
                    }
                }, 'primary');
                input.oninput = () => { review.disabled = input.value.trim() === source.body.trim(); };
                input.oninput();
                actions.replaceChildren(back, review);
                message('');
                input.focus();
            }
            function compare(result) {
                const nextSql = element('pre', result.proposed);
                nextSql.tabIndex = 0;
                nextSql.setAttribute('aria-label', 'Proposed definition');
                proposed.replaceChildren(element('h4', 'Proposed definition'), nextSql);
                const change = control('Continue editing', edit);
                const copy = control('Copy reviewed SQL', () => copyText(result.script, 'Reviewed SQL copied.'));
                if (!result.canApply) {
                    actions.replaceChildren(back, change, copy, control('Copy current definition', () => copyText(result.current, 'Current definition copied.')));
                    message(result.reason);
                    copy.focus();
                    return;
                }
                const apply = control('Apply definition', async () => {
                    if (busy) return;
                    busy = close.disabled = detail.inert = true;
                    message('Applying SQL definition…');
                    try {
                        await requestDefinition('applyDefinition', {revision:result.revision, preview:result.preview, definition:draft});
                        await picker.onchange();
                        if (!status.classList.contains('databaseError')) message('SQL definition updated.');
                    } catch (error) { message(error.message, true); }
                    finally {
                        busy = close.disabled = detail.inert = false;
                        picker.disabled = dialog.hasAttribute('data-editing-definition') || !objects?.length;
                    }
                }, 'primary');
                actions.replaceChildren(back, change, copy, apply);
                message('');
                nextSql.focus();
            }
            edit();
        } catch (error) {
            if (!signal.aborted) message(error.message, true);
        }
    }
    async function load() {
        detail.replaceChildren();
        picker.replaceChildren();
        picker.disabled = true;
        message('Loading database objects…');
        const {signal} = pending = new AbortController();
        try {
            ({objects} = await query('objects', {connection:profile.id}, signal));
            if (signal.aborted) return;
            picker.append(new Option('Choose an object', ''));
            for (const [kind, label] of Object.entries(kinds)) {
                const group = element('optgroup');
                group.label = label;
                objects.forEach((object, index) => {
                    if (object.kind === kind) group.append(new Option(object.name, String(index)));
                });
                if (group.children.length) picker.append(group);
            }
            picker.disabled = !objects.length;
            message(objects.length ? '' : 'No database objects are visible to this account.');
        } catch (error) {
            if (!signal.aborted) message(error.message, true);
        }
    }
    function render(object) {
        const heading = element('h3', object.name);
        const info = element('dl');
        for (const [label, text] of [
            ['Definer', object.definer], ['Table', object.table_name],
            ['Fires', object.timing && object.timing + ' ' + object.operation],
            ['Status', object.status], ['Time zone', object.time_zone],
            ['Scheduled for', object.execute_at], ['Repeats', object.interval_field && object.interval_value + ' ' + object.interval_field],
            ['Starts', object.starts_at], ['Ends', object.ends_at], ['Last ran', object.last_run],
            ['Runs as', object.security_type], ['Cursors declared', object.cursors?.join(', ') || (object.cursors ? 'None visible' : '')],
        ]) if (text) info.append(element('dt', label), element('dd', text));
        const definition = element('pre', object.definition ?? 'Definition unavailable for this account.');
        const actions = element('div');
        actions.className = 'toolbar';
        const output = element('div');
        const change = async (action, fields = {}) => {
            if (busy) return;
            busy = close.disabled = picker.disabled = detail.inert = true;
            message(action === 'run' ? 'Executing procedure…' : 'Updating database object…');
            try {
                const {kind, name, revision} = object;
                const result = await query('objectChange', {connection:profile.id, kind, name, revision, action,
                    ...fields});
                if (result.removed) {
                    await load();
                    if (objects.length) message('Object dropped.');
                } else if (result.updated) {
                    await picker.onchange();
                    if (!status.classList.contains('databaseError')) message(action === 'schedule' ? 'Event schedule updated.' : 'Event status updated.');
                } else {
                    output.replaceChildren();
                    for (const [index, rows] of result.results.entries()) {
                        const title = element('p', 'Result ' + (index + 1) + (rows.hasMore ? ' · First 100 rows' : ''));
                        const grid = element('div');
                        grid.className = 'dbGrid';
                        grid.tabIndex = 0;
                        output.append(title, grid);
                        renderGrid(rows, {table:title.textContent, widths:new Map()}, 0, grid);
                    }
                    message('Procedure finished.');
                }
            } catch (error) { message(error.message, true); }
            finally {
                busy = close.disabled = detail.inert = false;
                picker.disabled = !objects?.length;
            }
        };
        if (object.kind === 'trigger') actions.append(control('Open table', () => {
            dialog.close();
            selectTable(profile.id, profile.schema, object.table_name);
        }));
        detail.replaceChildren(heading, info, definition, actions);
        if (!databaseReadOnly) {
            if (object.definition && object.editable !== false) {
                const editor = control('Edit SQL', () => editDefinition(object));
                editor.dataset.editDefinition = '';
                actions.append(editor);
            }
            if (object.kind === 'event') {
                if (object.ownsEvent) {
                    const action = object.status === 'ENABLED' ? 'disable' : 'enable';
                    actions.append(control(action === 'disable' ? 'Disable event' : 'Enable event', () => change(action)));
                    const schedule = element('details');
                    const form = element('form');
                    const field = (label, name, input) => {
                        const row = element('label', label);
                        row.className = 'compactField';
                        input.name = name;
                        row.append(input);
                        form.append(row);
                        return row;
                    };
                    const scheduleMode = element('select');
                    scheduleMode.append(new Option('Once', 'once'), new Option('Repeating', 'every'));
                    scheduleMode.value = object.interval_field ? 'every' : 'once';
                    field('Schedule', 'repeat', scheduleMode);
                    function dateField(label, name, value) {
                        const input = element('input');
                        input.type = 'datetime-local';
                        input.step = '1';
                        input.value = (value ?? '').replace(' ', 'T');
                        return field(label, name, input);
                    }
                    const date = dateField('Run at (' + object.time_zone + ')', 'executeAt', object.execute_at);
                    const interval = element('input');
                    interval.type = 'number';
                    interval.min = '1';
                    interval.max = '999999';
                    interval.value = object.interval_value || '1';
                    const frequency = field('Repeat every', 'interval', interval);
                    const unit = element('select');
                    for (const option of ['SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'QUARTER', 'YEAR']) {
                        unit.append(new Option(option.toLowerCase(), option));
                    }
                    if (object.interval_field) unit.value = object.interval_field;
                    const unitRow = field('Interval unit', 'unit', unit);
                    const start = dateField('Starts', 'startsAt', object.starts_at);
                    const end = dateField('Ends', 'endsAt', object.ends_at);
                    scheduleMode.onchange = () => {
                        const repeat = scheduleMode.value === 'every';
                        date.hidden = repeat;
                        date.querySelector('input').required = !repeat;
                        frequency.hidden = unitRow.hidden = start.hidden = end.hidden = !repeat;
                    };
                    scheduleMode.onchange();
                    const save = element('button', 'Save schedule');
                    save.type = 'submit';
                    save.className = 'compactButton primary';
                    form.onsubmit = event => {
                        event.preventDefault();
                        change('schedule', Object.fromEntries(new FormData(form)));
                    };
                    form.append(save);
                    schedule.append(element('summary', 'Edit schedule'), form);
                    detail.append(schedule);
                }
                const definitionText = object.definition?.trim() ?? '';
                const statements = splitQueries(definitionText);
                if (statements.length === 1 && /^(INSERT|UPDATE|DELETE)\b/i.test(statements[0])) {
                    actions.append(control('Review event body in SQL', () => {
                        dialog.close();
                        openQueryTab(profile.id, ++nextQueryName, statements[0]);
                        queryEditor.focus();
                    }));
                }
            }
            if (object.kind === 'procedure' && object.params.every(param => param.mode === 'IN')) {
                const form = element('form');
                const fields = object.params.map(param => {
                    const row = element('label', param.name + ' · ' + param.type);
                    row.className = 'compactField';
                    const input = element('input');
                    input.type = 'text';
                    row.append(input);
                    form.append(row);
                    return input;
                });
                const run = element('button', 'Execute procedure');
                run.type = 'submit';
                run.className = 'compactButton primary';
                form.append(run);
                form.onsubmit = event => {
                    event.preventDefault();
                    change('run', {arguments:JSON.stringify(fields.map(field => field.value))});
                };
                detail.append(form);
            }
            const remove = element('details');
            remove.append(element('summary', 'Drop ' + object.kind), element('p', 'This permanently removes ' + object.name + '.'),
                control('Drop ' + object.kind, () => change('drop'), 'danger'));
            detail.append(remove);
        }
        detail.append(output);
    }
    picker.onchange = async () => {
        pending?.abort();
        delete dialog.dataset.editingDefinition;
        detail.replaceChildren();
        const object = picker.value && objects[Number(picker.value)];
        if (!object) return message('');
        message('Loading object details…');
        const {signal} = pending = new AbortController();
        try {
            const result = await query('objectDetail', {connection:profile.id, ...object}, signal);
            if (!signal.aborted) { render(result); message(''); }
        } catch (error) {
            if (!signal.aborted) message(error.message, true);
        }
    };
    toggle.onclick = () => {
        profile = profiles.get(currentConnection);
        if (!profile || dialog.open) return;
        delete dialog.dataset.editingDefinition;
        byId('dbObjectsTitle').textContent = profile.schema + ' objects';
        dialog.showModal();
        load();
    };
    close.onclick = () => dialog.close();
    dialog.oncancel = event => { if (busy) event.preventDefault(); };
    dialog.onclose = () => pending?.abort();
}

export function startDatabase() {
    startSidebarResize(sidebar);
    if (matchMedia('(max-width: 720px)').matches) {
        sidebar.hidden = true;
        byId('toggleExplorer').setAttribute('aria-expanded', 'false');
    }
    queryEditor = startQueryEditor((profile,mode)=>openTransfer(profile,mode));
    startDatabaseObjects();
    function refreshStructure(profile, table) {
        for (const tab of tabs) {
            if (tab.connection !== profile.id) continue;
            if (tab.kind === 'schema') {
                schemaDiagram.refresh(tab);
            } else if (tab.kind === 'table' && tab.table === table) {
                tab.pending?.abort();
                tab.pending = tab.result = tab.selectedId = tab.sort = tab.requestedPage = undefined;
                tab.error = '';
                tab.columns = tab.filters = tab.filterDraft = [];
                tab.widths.clear();
                tab.rowsNeedRefresh = true;
                queryEditor.resetOutput(tab.sql);
                tab.sql.showResults = false;
                if (tab === selected) {
                    filterRows.replaceChildren();
                    setFiltersOpen(false);
                    paintTable(tab);
                    if (tab.mode !== 'columns') {
                        tab.rowsNeedRefresh = false;
                        loadRows(tab.page);
                    } else writeDatabaseUrl(undefined, true);
                }
            }
        }
        tableInspector.invalidate(profile, table);
    }
    const schemaEditor = startSchemaEditor(query, (profile, table) => {
        refreshStructure(profile, table);
        notify('Schema changes applied.');
    });
    const openTransfer = startDatabaseTools(query, databaseReadOnly, () => profiles.get(currentConnection), () => selected?.table, hasConnectionDrafts, async (profile, result) => {
        if (result.table) {
            refreshStructure(profile, result.table);
            if (result.created) await loadTables(profile, true);
            if (connectionReady(profile.id)) selectTable(profile.id,profile.schema,result.table);
        } else {
            if (result.verified) {
                findTable.value = '';
                await loadTables(profile,true);
            }
            const changed = new Set(result.summary.map(entry => entry.table));
            for (const tab of tabs) {
                if (tab.connection !== profile.id || tab.kind !== 'table' || !changed.has(tab.table)) continue;
                if (tab === selected && tab.mode !== 'columns') loadRows(tab.page);
                else tab.rowsNeedRefresh = true;
            }
        }
    });
    tableInspector = startTableInspector((connection, table, signal) => query('structure', {connection, table}, signal),
        (profile, table) => {
            selectTable(profile.id, profile.schema, table);
            byId('dbRowsMode').click();
        }, () => inspectEntity(), schemaEditor);
    schemaDiagram = startSchemaDiagram(byId, (connection, signal) => query('schema', {connection}, signal),
        (tab, table) => {
            const profile = profiles.get(tab.connection);
            if (profile) selectTable(profile.id, profile.schema, table);
        }, openSchema, inspectEntity, profiles);
    byId('dbSchemaToggle').onclick = () => {
        const preferred = activeTab?.connection ?? currentConnection ?? lastDiagram?.connection;
        openSchema(profiles.has(preferred) ? preferred : sortedProfiles()[0]?.id);
    };
    picker.onchange = () => {
        showConnection(profiles.get(picker.value));
        writeDatabaseUrl();
    };
    findTable.oninput = filterTables;
    byId('dbRetryTables').onclick = () => loadTables(profiles.get(currentConnection), true);
    startConnectionMenu();
    byId('dbRefreshConnections').onclick = () => loadConnections(true);
    byId('dbEmptyRetry').onclick = () => loadConnections(true);
    byId('dbEmptyAdd').onclick = () => byId('dbAddConnection').click();
    connectionForm = startConnectionForm();
    rowEditor = startRowEditor(query, () => {
        if (history.state?.databaseForm) history.back();
        else writeDatabaseUrl(currentDatabaseParams(), true);
    }, (tab, action, same, bulk) => {
        if (action !== 'insert') tab.selectedId = undefined;
        tab.multiRows = undefined;
        if (same) writeDatabaseUrl(currentDatabaseParams(), true);
        if (tab === selected && !document.querySelector('#dbRowDialog[open]')) loadRows(tab.page);
        else tab.rowsNeedRefresh = true;
        notify(action === 'delete' ? (bulk ? 'Rows deleted.' : 'Row deleted.') : action === 'edit' ? (bulk ? 'Rows saved.' : 'Row saved.') : 'Row inserted.');
    }, stageCellChanges);
    protectDatabaseDrafts(() => rowEditor.hasDraft() || schemaEditor.hasDraft() || tabs.some(tab =>
        tab.kind === 'query' ? !!tab.draft.trim() : tab.kind === 'table' && (tab.cellDraft?.size || tab.sql.draft !== tableSelect(tab.table, tab.connection))));
    byId('dbSaveDraft').onclick = () => saveCellDraft(selected);
    byId('dbDiscardDraft').onclick = async event => {
        const tab = selected;
        if (!tab?.cellDraft?.size || tab.savingCells) return;
        if (!await decide('Discard all staged edits for this table?', 'Discard edits', event.currentTarget) || tab.savingCells) return;
        tab.cellDraft.clear();
        if (tab.staleConnection) return closeTab(tab);
        syncCellDraft(tab);
        paintTable(tab);
    };
    for (const action of rowActions) {
        const name = action[0].toUpperCase() + action.slice(1);
        byId('db' + name + 'Row').onclick = () => {
            if (!selected || selected.savingCells) return;
            const ids = selectedRows(selected);
            if (action === 'delete' && ids.length > 1) return rowEditor.show(selected, action, undefined, ids);
            const id = action === 'insert' ? undefined : selected.selectedId;
            const params = currentDatabaseParams();
            delete params.id;
            params.action = action;
            if (id !== undefined) params.id = id;
            writeDatabaseUrl(params, false, true);
            rowEditor.show(selected, action, id);
        };
    }
    byId('dbBulkEdit').onclick = () => {
        if (selected && !selected.savingCells) rowEditor.show(selected, 'edit', undefined, selectedRows(selected));
    };
    addEventListener('popstate', () => {
        if (catalogLoaded) restoreDatabaseUrl();
    });
    refreshIcons(byId('workspaceDatabase'));
    refreshIcons(document.querySelector('.databaseViews'));
    filterToggle.onclick = () => {
        const open = !filterPanel.hasAttribute('open');
        setFiltersOpen(open);
        if (open) (filterRows.querySelector('select') ?? appendFilter()).focus();
    };
    addFilter.onclick = () => appendFilter().focus();
    filters.onsubmit = event => {
        event.preventDefault();
        selected.filters = [...filterRows.children].map(row => {
            const [column, operator, value] = row.querySelectorAll('select, input');
            return {column:column.value, operator:operator.value, value:value.hidden ? '' : value.value};
        });
        filterCount();
        setFiltersOpen(false);
        loadRows(1);
    };
    byId('dbClearFilters').onclick = () => {
        filterRows.replaceChildren();
        filters.requestSubmit();
    };
    findRow.oninput = () => {
        if (!selected) return;
        selected.rowSearch = findRow.value;
        selected.multiRows = undefined;
        filterVisibleRows(selected);
        syncRowSelection(selected);
    };
    function changeTableMode(mode) {
        if (!selected || selected.mode === mode) return;
        if (!grid.hidden && !byId('dbTablePreview').hidden) {
            selected.scrollLeft = grid.scrollLeft;
            selected.scrollTop = grid.scrollTop;
        }
        selected.mode = mode;
        paintTable(selected);
        if (mode === 'rows' && selected.rowsNeedRefresh) {
            selected.rowsNeedRefresh = false;
            loadRows(selected.page);
        }
        writeDatabaseUrl();
    }
    byId('dbRowsMode').onclick = () => {
        if (!selected && lastTable) activateTab(lastTable);
        changeTableMode('rows');
        queryEditor.showPreview();
    };
    byId('dbColumnsMode').onclick = () => {
        if (!selected && lastTable) activateTab(lastTable);
        changeTableMode('columns');
    };
    byId('dbRetryRows').onclick = () => loadRows(selected.requestedPage);
    previous.onclick = () => loadRows(selected.page - 1);
    next.onclick = () => loadRows(selected.page + 1);
    loadConnections();
    return () => {
        if (databaseView === 'schema') return schemaDiagram.refresh(activeTab);
        if (databaseView === 'browse' && selected?.mode === 'columns') return tableInspector.refresh();
        if (databaseView === 'browse' && selected) return loadRows(selected.page);
        return loadConnections();
    };
}
