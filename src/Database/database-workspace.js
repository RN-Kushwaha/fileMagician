import { ChevronDown, ChevronLeft, ChevronRight, ChevronUp, ClipboardPaste, Code, Columns3, Copy, Maximize, Minus, createIcons, Database, Ellipsis, History, ListFilter, PanelTop, Pencil, Play, Plug, Plus, RefreshCw, Save, Search, Star, Table2, Trash2, Workflow, X } from 'lucide';
import { byId, fail, notify, request } from '../Shared/js/api.js';
import { decide } from '../Shared/js/panels.js';
import { routeUrl, withSettingsState } from '../Shared/js/routes.js';
import { startSidebarResize } from '../Shared/js/sidebarResize.js';
import { startSchemaDiagram } from './schema-diagram.js';
import { startTableInspector } from './table-inspector.js';
import { startSchemaEditor } from './schema-editor.js';
import { rowActions, startRowEditor } from './row-editor.js';

const operators = {equals:'Equals', contains:'Contains', null:'Is NULL', 'not-null':'Is not NULL'};
const sidebar = byId('databaseSidebar');
const profiles = new Map();
const tableList = byId('databaseTableList');
const picker = byId('databaseConnectionPicker');
const connectionMenu = byId('databaseConnectionMenu');
const menuButton = byId('databaseConnectionMenuButton');
const status = byId('databaseStatus');
const grid = byId('databaseGrid');
const structure = byId('databaseStructure');
const findRow = byId('databaseFindRow');
const pager = byId('databasePager');
const previous = byId('databasePrevious');
const next = byId('databaseNext');
const filters = byId('databaseFilters');
const filterRows = byId('databaseFilterRows');
const filterToggle = byId('databaseFilterToggle');
const addFilter = byId('databaseAddFilter');
const icons = {ChevronDown, ChevronLeft, ChevronRight, ChevronUp, ClipboardPaste, Code, Columns3, Copy, Maximize, Minus, Database, Ellipsis, History, ListFilter, PanelTop, Pencil, Play, Plug, Plus, RefreshCw, Save, Search, Star, Table2, Trash2, Workflow, X};
const refreshIcons = root => createIcons({root, icons});
const query = (operation, fields = {}, signal) => request(routeUrl('databaseApi'), {operation, ...fields}, {signal, cache:'no-store'});
let selected;
const tabs = [];
const tabList = byId('databaseTabs');
let activeTab;
let lastTable;
let lastQuery;
let nextTabId = 0;
let nextQueryName = 0;
let catalogRequest;
let catalogLoaded = false;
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
const findTable = byId('databaseFindTable');
let renderedProfile;
let renderedTables;
let renderedLink;
const connectionStatus = byId('databaseConnectionsStatus');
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
    byId('databaseEmptyStatus').textContent = message ?? (profile
        ? 'Select a table in ' + profile.schema + '.'
        : 'Select a database connection in the sidebar.');
}

function showDatabaseView(view) {
    databaseView = view;
    byId('databaseEmpty').hidden = view !== 'idle';
    byId('databaseBrowse').hidden = view !== 'browse';
    byId('databaseQueryView').hidden = view !== 'query';
    byId('databaseDiagram').hidden = view !== 'schema';
    byId('databaseSchemaToggle').setAttribute('aria-pressed', String(view === 'schema'));
    byId('databaseResultsToolbar').hidden = view !== 'browse';
    if (view !== 'query' && view !== 'browse') queryEditor.hideControls();
    byId('databaseTableSqlToggle').hidden = view !== 'browse' || selected?.mode === 'columns';
    byId('databaseQueryToggle').setAttribute('aria-pressed', String(view === 'query'));
    byId('databaseTitle').textContent = activeTab?.title ?? 'Database';
    for (const tab of tabs) {
        const current = view !== 'idle' && tab === activeTab;
        tab.element.toggleAttribute('data-active', current);
        tab.trigger.setAttribute('aria-selected', String(current));
        tab.trigger.tabIndex = current || (view === 'idle' && tab === activeTab) ? 0 : -1;
    }
    if (!activeTab && tabs.length) tabs[0].trigger.tabIndex = 0;
    filterToggle.hidden = view !== 'browse' || !selected?.columns.length;
}

function setStatus(message, error = false) {
    status.hidden = !message;
    status.classList.toggle('databaseError', error);
    status.textContent = message;
    byId('databaseRetryRows').hidden = !error;
}

function setFiltersOpen(open) {
    if (selected) selected.filtersOpen = open;
    filters.hidden = !open || selected?.mode === 'columns';
    filterToggle.setAttribute('aria-expanded', String(open));
}

function filterCount() {
    addFilter.disabled = filterRows.children.length >= 5;
    const count = selected.filters.length;
    const label = count ? `Filters (${count})` : 'Filters';
    filterToggle.querySelector('span').textContent = label;
    filterToggle.setAttribute('aria-label', label);
}

function appendFilter(filter = {}) {
    const row = element('div');
    row.className = 'databaseFilterRow';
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
    }
    column.onchange = () => updateOperators(operator.value);
    operator.onchange = updateValue;
    updateOperators(filter.operator);
    value.value = filter.value ?? '';
    const remove = button('Remove filter', 'x');
    remove.onclick = () => { row.remove(); filterCount(); addFilter.focus(); };
    row.append(column, operator, value, remove);
    filterRows.append(row);
    refreshIcons(row);
    filterCount();
    return column;
}

function syncRowSelection(tab) {
    const result = tab.result;
    const selectedId = tab.selectedId;
    const available = result?.rowIds?.includes(selectedId) === true;
    byId('databaseRowActions').hidden = !result?.insertable;
    for (const action of ['Edit', 'Duplicate', 'Delete']) byId('database' + action + 'Row').disabled = !available;
    for (const row of grid.querySelectorAll('tr[data-row-id]')) {
        const active = row.dataset.rowId === selectedId;
        row.toggleAttribute('data-selected', active);
        row.querySelector('button').setAttribute('aria-pressed', String(active));
    }
}

function selectRow(tab, id) {
    tab.selectedId = id;
    syncRowSelection(tab);
    writeDatabaseUrl();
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
                selectRow(state, id);
            };
            const control = element('button', rowNumber);
            control.type = 'button';
            control.setAttribute('aria-label', 'Select row ' + rowNumber);
            control.onclick = () => selectRow(state, id);
            number.replaceChildren(control);
        }
        number.scope = 'row';
        number.className = 'databaseRowNumber';
        row.append(number);
        for (const value of values) {
            const cell = row.insertCell();
            cell.classList.add('databaseCellValue');
            cell.textContent = value ?? 'NULL';
            if (value === null) cell.className = 'databaseNull';
            else cell.title = value;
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
    byId('databaseRowCount').textContent = terms.length ? `${matches} of ${rows.length} rows on this page`
        : `${rows.length} ${rows.length === 1 ? 'row' : 'rows'} on this page`;
}

function paintTable(state) {
    if (state !== selected || databaseView !== 'browse') return;
    if (state.pending) grid.setAttribute('aria-busy', 'true');
    else grid.removeAttribute('aria-busy');
    const hasResult = !!state.result && !state.error;
    const showColumns = state.mode === 'columns';
    byId('databaseRowsMode').setAttribute('aria-pressed', String(!showColumns));
    byId('databaseColumnsMode').setAttribute('aria-pressed', String(showColumns));
    findRow.value = state.rowSearch ?? '';
    filters.hidden = showColumns || !state.filtersOpen;
    structure.hidden = !showColumns;
    grid.hidden = !hasResult || showColumns;
    if (hasResult && !showColumns) {
        renderGrid(state.result, state, state.scrollLeft ?? 0);
        grid.scrollTop = state.scrollTop ?? 0;
        filterVisibleRows(state);
        syncRowSelection(state);
    }
    pager.hidden = !hasResult || showColumns;
    byId('databaseRowDuration').textContent = state.elapsed === undefined ? '' : state.elapsed + ' ms';
    byId('databasePage').textContent = `Page ${state.page}`;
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
    state.pending?.abort();
    const {signal} = state.pending = new AbortController();
    state.requestedPage = page;
    if (!byId('databaseRowDialog').open) writeDatabaseUrl();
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
        if (state === selected && databaseView === 'browse' && !grid.hidden && !byId('databaseTablePreview').hidden) {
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
    trigger.id = 'database-tab-' + ++nextTabId;
    trigger.title = tab.title;
    trigger.setAttribute('role', 'tab');
    trigger.setAttribute('aria-controls', tab.kind === 'table' ? 'databaseBrowse' : tab.kind === 'schema' ? 'databaseDiagram' : 'databaseQueryView');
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
            closeTab(tab);
        }
    };
    const close = button('Close ' + (tab.kind === 'table' ? 'table ' : '') + tab.title, 'x');
    close.classList.add('databaseTabClose');
    close.onclick = () => closeTab(tab);
    wrapper.append(trigger, close);
    Object.assign(tab, {element:wrapper, trigger});
    tabs.push(tab);
    if (tab.kind === 'table') updateTableTabTooltips();
    tabList.append(wrapper);
    byId('databaseTabbar').hidden = false;
    refreshIcons(wrapper);
    activateTab(tab);
    return tab;
}

function leaveTab() {
    if (activeTab?.kind === 'table') {
        activeTab.filterDraft = [...filterRows.children];
        if (!grid.hidden && databaseView === 'browse' && !byId('databaseTablePreview').hidden) {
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
        byId('databaseBrowse').setAttribute('aria-labelledby', tab.trigger.id);
        showDatabaseView('browse');
        if (!same) {
            filterRows.replaceChildren(...(tab.filterDraft ?? []));
            setFiltersOpen(!!tab.filtersOpen);
            paintTable(tab);
            queryEditor.paint(tab);
        }
    } else if (tab.kind === 'schema') {
        lastDiagram = tab;
        byId('databaseDiagram').setAttribute('aria-labelledby', tab.trigger.id);
        showDatabaseView('schema');
        if (!same) schemaDiagram.show(tab);
    } else {
        lastQuery = tab;
        byId('databaseQueryView').setAttribute('aria-labelledby', tab.trigger.id);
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
    if (tab === lastQuery) lastQuery = tabs.findLast(item => item.kind === 'query');
    if (tab === lastDiagram) lastDiagram = tabs.findLast(item => item.kind === 'schema');
    byId('databaseTabbar').hidden = !tabs.length;
    if (!wasActive) {
        if (!activeTab) showDatabaseView(databaseView);
        (activeTab?.trigger ?? tabs[0]?.trigger ?? byId('databaseAddConnection')).focus();
        return;
    }
    if (tab.kind === 'schema') schemaDiagram.leave(tab);
    activeTab = selected = undefined;
    const nextTab = tabs[index] ?? tabs.at(-1);
    if (nextTab && databaseView !== 'idle') activateTab(nextTab, true);
    else {
        showConnection(profiles.get(currentConnection));
        writeDatabaseUrl();
        (nextTab?.trigger ?? byId('databaseAddConnection')).focus();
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
            sql:{connection, draft:tableSelect(table), widths:new Map(), logs:[]}});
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

function profileLabel({schema, name}) {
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
    byId('databaseTableCount').textContent = total ? (term ? visible + ' / ' + total : String(total)) : '';
    const profile = profiles.get(currentConnection);
    byId('databaseRetryTables').hidden = !profile?.error;
    connectionStatus.textContent = profile?.error || (profile?.pending ? 'Loading tables…' :
        !profiles.size ? 'Add a MySQL or MariaDB connection to get started.' :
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
    byId('databaseTableHeader').hidden = !profile;
    menuButton.disabled = !profile;
    filterTables();
}

async function loadTables(profile, refresh = false) {
    if (!profile || (!refresh && (profile.pending || profile.tables || profile.error))) return;
    profile.pending?.abort();
    const {signal} = profile.pending = new AbortController();
    profile.error = '';
    if (profile.id === currentConnection) renderTableList();
    try {
        const {tables} = await query('tables', {connection:profile.id}, signal);
        if (!signal.aborted) profile.tables = tables;
    } catch (error) {
        if (!signal.aborted) profile.error = error.message;
    } finally {
        if (!signal.aborted) {
            profile.pending = undefined;
            if (profiles.get(currentConnection) === profile) renderTableList();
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
}

function clearConnectionTabs(id) {
    for (const tab of [...tabs]) {
        if (tab.kind !== 'query' && tab.connection === id) closeTab(tab);
    }
}

function savePins() {
    try { localStorage.setItem(pinsKey, JSON.stringify([...pins])); }
    catch { /* Keep the current page's pin preferences. */ }
}

function startConnectionMenu() {
    const pin = byId('databasePinConnection');
    const edit = byId('databaseEditConnection');
    const test = byId('databaseTestConnection');
    const remove = byId('databaseDeleteConnection');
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
            (profiles.size ? picker : byId('databaseAddConnection')).focus();
            notify('Connection deleted.');
        } catch (error) { fail(error); }
    };
}

function connectionFieldsFromUrl(value) {
    let url;
    try { url = new URL(value); } catch { /* Report the accepted format below. */ }
    if (!url || !['mysql:', 'mariadb:'].includes(url.protocol)) {
        throw new Error('Use a mysql:// or mariadb:// connection URL.');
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
    return {user, password, schema, host:url.hostname, port:url.port || '3306'};
}

function startConnectionForm() {
    const dialog = byId('databaseConnectionDialog');
    const form = byId('databaseConnectionForm');
    const urlImport = byId('databaseUrlImport');
    const connectionUrl = byId('databaseConnectionUrl');
    const importUrl = byId('databaseImportUrl');
    const hint = byId('databasePasswordHint');
    const feedback = byId('databaseConnectionStatus');
    const submitters = form.querySelectorAll('button[type=submit]');
    let busy = false;
    let editing;
    function message(text, error = false) {
        feedback.classList.toggle('databaseError', error);
        feedback.textContent = text;
    }
    function open(connection) {
        if (dialog.open || busy) return;
        form.reset();
        message('');
        editing = connection ? {id:connection.id, revision:connection.revision} : undefined;
        byId('databaseConnectionTitle').textContent = editing ? 'Edit connection' : 'Add connection';
        urlImport.hidden = !!editing;
        connectionUrl.removeAttribute('aria-invalid');
        hint.hidden = !editing;
        if (editing) {
            for (const field of ['name', 'schema', 'host', 'port', 'user']) form.elements.namedItem(field).value = connection[field];
        }
        dialog.showModal();
    }
    function dismiss() {
        if (!dialog.open) return;
        form.reset();
        dialog.close();
    }
    function close() {
        dismiss();
        if (history.state?.databaseForm) history.back();
        else writeDatabaseUrl(currentDatabaseParams(), true);
    }
    function fillFromUrl() {
        if (busy || editing) return;
        try {
            const fields = connectionFieldsFromUrl(connectionUrl.value.trim());
            for (const [name, value] of Object.entries(fields)) form.elements.namedItem(name).value = value;
            const name = form.elements.namedItem('name');
            if (!name.value.trim()) name.value = fields.schema;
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
    byId('databaseAddConnection').onclick = () => {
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
    form.onsubmit = async event => {
        event.preventDefault();
        if (busy) return;
        if (!editing && connectionUrl.value.trim()) {
            fillFromUrl();
            return;
        }
        const operation = event.submitter?.value === 'save' ? (editing ? 'update' : 'save') : 'test';
        const fields = Object.fromEntries(new FormData(form));
        if (editing) Object.assign(fields, {connection:editing.id, revision:editing.revision});
        busy = true;
        form.setAttribute('aria-busy', 'true');
        for (const button of submitters) button.disabled = true;
        const inputs = form.querySelectorAll('input');
        for (const input of inputs) input.readOnly = true;
        message(operation === 'test' ? 'Testing connection…' : 'Testing and saving…');
        try {
            const result = await query(operation, fields);
            if (operation === 'test') {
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
                if (dialog.open) {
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
            for (const input of inputs) input.readOnly = false;
            for (const button of submitters) button.disabled = false;
        }
    };
    return {open, dismiss};
}

async function loadConnections(refreshTables = false) {
    catalogRequest?.abort();
    const {signal} = catalogRequest = new AbortController();
    if (!profiles.size) connectionStatus.textContent = 'Loading database connections…';
    try {
        const {connections} = await query('connections', {}, signal);
        if (signal.aborted) return;
        catalogLoaded = true;
        const before = new Map(profiles);
        profiles.clear();
        for (const profile of connections) {
            const previous = before.get(profile.id);
            if (previous?.schema === profile.schema) {
                previous.name = profile.name;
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
        if (!refreshTables && !byId('databaseConnectionDialog').open) restoreDatabaseUrl();
        if (refreshTables) loadTables(profiles.get(currentConnection), true);
    } catch (error) {
        if (!signal.aborted) connectionStatus.textContent = error.message;
    }
}

function tableSelect(table) {
    return 'SELECT * FROM `' + table.replaceAll('`', '``') + '` LIMIT 25;';
}

function startQueryEditor() {
    const view = byId('databaseQueryView');
    const toggle = byId('databaseQueryToggle');
    const form = byId('databaseQueryForm');
    const input = byId('databaseSql');
    const connection = byId('databaseQueryConnection');
    const run = byId('databaseRunQuery');
    const output = byId('databaseQueryGrid');
    const feedback = byId('databaseQueryStatus');
    const results = byId('databaseQueryResults');
    const inlineEditor = byId('databaseTableQueryEditor');
    const inlineResults = byId('databaseTableQueryResults');
    const preview = byId('databaseTablePreview');
    const editorToggle = byId('databaseTableSqlToggle');
    const showRows = byId('databaseShowTableRows');
    const viewport = byId('databaseConsoleBody');
    const panel = byId('databaseConsole');
    const connectionField = byId('databaseQueryConnectionField');
    const consoleToggle = byId('databaseConsoleToggle');
    const grip = byId('databaseConsoleGrip');
    const clear = byId('databaseConsoleClear');
    const consoleLog = byId('databaseConsoleLog');
    const consoleEmpty = byId('databaseConsoleEmpty');
    const log = consoleLog.tBodies[0];
    let connections = new Map();
    let historyHeight = 160;

    const queryState = tab => tab?.kind === 'query' ? tab : tab?.sql;
    const currentQuery = () => queryState(activeTab);
    function newQuery() {
        const source = activeTab;
        const preferred = source?.connection ?? currentConnection;
        const id = connections.has(preferred) ? preferred : connections.keys().next().value ?? '';
        const draft = source?.kind === 'table' ? tableSelect(source.table) : '';
        openQueryTab(id, ++nextQueryName, draft);
        input.focus();
    }
    toggle.onclick = () => {
        if (!view.hidden) {
            if (lastTable) activateTab(lastTable);
            else {
                showConnection(profiles.get(currentConnection));
                writeDatabaseUrl();
            }
        } else if (lastQuery) {
            activateTab(lastQuery);
            input.focus();
        } else newQuery();
    };
    byId('databaseNewQuery').onclick = newQuery;

    function setConsole(open) {
        panel.hidden = !open;
        consoleToggle.setAttribute('aria-expanded', String(open));
        if (open) sizeConsole(historyHeight);
    }
    consoleToggle.onclick = () => {
        const state = currentQuery();
        if (state) setConsole(state.historyOpen = panel.hidden);
    };
    byId('databaseConsoleClose').onclick = () => {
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
            for (const text of entry) row.insertCell().textContent = text;
        }
        consoleLog.hidden = !log.rows.length;
        consoleEmpty.hidden = !!log.rows.length;
        clear.disabled = !log.rows.length;
        byId('databaseConsoleCount').textContent = String(log.rows.length);
    }
    function report(tab, queryText, state, details) {
        tab.logs.unshift([new Date().toLocaleTimeString(), state, queryText, details]);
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
    function paintResult(tab) {
        if (tab !== currentQuery() || databaseView === 'idle') return;
        if (tab.result && !tab.pending && !tab.error) {
            renderGrid(tab.result, {table:'Query results', widths:tab.widths}, tab.scrollLeft ?? 0, output);
            output.scrollTop = tab.scrollTop ?? 0;
        } else {
            output.replaceChildren();
            output.hidden = true;
        }
        run.disabled = !!tab.pending || !connections.has(tab.connection);
        setFeedback(tab.pending ? 'Running query…' : tab.error || tab.summary || '', !!tab.error);
    }
    function resetOutput(tab) {
        tab.pending?.abort();
        tab.pending = tab.result = undefined;
        tab.summary = tab.error = '';
        tab.scrollLeft = tab.scrollTop = 0;
        tab.widths.clear();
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
        consoleToggle.hidden = tableMode;
        connectionField.hidden = connection.disabled = inline;
        setConsole(!tableMode && !!queryState(owner).historyOpen);
        byId('databaseResultsTools').hidden = !inline || tableMode || queryResults || !owner.result || !!owner.error;
    }
    function paint(owner) {
        const tab = queryState(owner);
        const inline = owner.kind === 'table';
        if (inline) {
            inlineEditor.append(form);
            inlineResults.append(results);
        } else view.append(form, results);
        input.value = tab.draft;
        paintConnections(tab);
        paintLayout(owner);
        paintResult(tab);
        paintConsole(tab);
    }
    function leave(owner) {
        const tab = queryState(owner);
        tab.draft = input.value;
        if (!output.hidden && (databaseView === 'query' || !inlineResults.hidden)) {
            tab.scrollLeft = output.scrollLeft;
            tab.scrollTop = output.scrollTop;
        }
    }
    function showPreview() {
        if (!activeTab?.sql) return;
        leave(activeTab);
        activeTab.sql.showResults = false;
        paintLayout(activeTab);
    }
    showRows.onclick = () => {
        showPreview();
        (inlineEditor.hidden ? byId('databaseRowsMode') : input).focus();
    };
    editorToggle.onclick = () => {
        activeTab.editorCollapsed = !activeTab.editorCollapsed;
        paintLayout(activeTab);
    };
    connection.onchange = () => {
        const tab = currentQuery();
        if (!tab || connection.disabled) return;
        tab.connection = connection.value;
        selectConnection(tab.connection);
        resetOutput(tab);
        paintResult(tab);
        writeDatabaseUrl();
    };
    input.oninput = () => { currentQuery().draft = input.value; };
    input.onkeydown = event => {
        if (event.key !== 'Enter' || !(event.ctrlKey || event.metaKey)) return;
        event.preventDefault();
        if (!run.disabled) form.requestSubmit();
    };
    form.onsubmit = async event => {
        event.preventDefault();
        const tab = currentQuery();
        if (!tab || run.disabled || !connections.has(tab.connection)) return;
        tab.draft = input.value;
        const sql = tab.draft.trim();
        if (activeTab.kind === 'table') {
            tab.showResults = true;
            paintLayout(activeTab);
        }
        if (!sql) { tab.error = 'Enter a SELECT query.'; paintResult(tab); input.focus(); return; }
        const {signal} = tab.pending = new AbortController();
        tab.error = '';
        tab.scrollLeft = tab.scrollTop = 0;
        const start = performance.now();
        paintResult(tab);
        try {
            const result = await query('query', {connection:tab.connection, sql}, signal);
            if (signal.aborted) return;
            tab.result = result;
            const count = result.rows.length;
            tab.summary = count + (count === 1 ? ' row shown' : ' rows shown') + (result.hasMore ? ' · Result limit reached' : '')
                + ' · ' + Math.round(performance.now() - start) + ' ms';
            report(tab, sql, 'Complete', tab.summary);
        } catch (error) {
            if (signal.aborted) return;
            tab.error = error.message;
            report(tab, sql, 'Error', tab.error);
        } finally {
            if (!signal.aborted) {
                tab.pending = undefined;
                paintResult(tab);
            }
        }
    };
    function syncConnections(changedId) {
        const before = connections;
        connections = new Map(sortedProfiles().map(profile => [profile.id, profileLabel(profile)]));
        for (const tab of tabs) {
            if (tab.kind !== 'query') continue;
            if (tab.connection === changedId || (before.has(tab.connection) && !connections.has(tab.connection))) resetOutput(tab);
        }
        const tab = currentQuery();
        if (tab) {
            paintConnections(tab);
            run.disabled = !!tab.pending || !connections.has(tab.connection);
            if (tab.connection === changedId || !connections.has(tab.connection)) paintResult(tab);
        }
    }
    function hideControls() {
        connectionField.hidden = connection.disabled = showRows.hidden = run.hidden = consoleToggle.hidden = true;
        setConsole(false);
    }
    syncConnections();
    return {paint, leave, paintLayout, showPreview, syncConnections, resetOutput, hideControls};
}

function syncSchemaConnections() {
    const options = sortedProfiles().map(profile => ({id:profile.id, label:profileLabel(profile)}));
    byId('databaseSchemaToggle').disabled = !options.length;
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
        addTab({kind:'query', title:'Query ' + number, number, connection, draft, widths:new Map(), logs:[]});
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
    const params = new URLSearchParams(location.search);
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
        else if (view === 'query') {
            const number = params.get('query') ?? '';
            openQueryTab(profile?.id ?? '', /^[1-9]\d{0,5}$/.test(number) ? Number(number) : 1);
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

export function startDatabase() {
    startSidebarResize(sidebar);
    if (matchMedia('(max-width: 720px)').matches) {
        sidebar.hidden = true;
        byId('toggleExplorer').setAttribute('aria-expanded', 'false');
    }
    queryEditor = startQueryEditor();
    const schemaEditor = startSchemaEditor(query, (profile, table) => {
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
                    tab.filtersOpen = false;
                    paintTable(tab);
                    if (tab.mode !== 'columns') {
                        tab.rowsNeedRefresh = false;
                        loadRows(tab.page);
                    } else writeDatabaseUrl(undefined, true);
                }
            }
        }
        tableInspector.invalidate(profile, table);
        notify('Schema changes applied.');
    });
    tableInspector = startTableInspector((connection, table, signal) => query('structure', {connection, table}, signal),
        (profile, table) => {
            selectTable(profile.id, profile.schema, table);
            byId('databaseRowsMode').click();
        }, () => inspectEntity(), schemaEditor);
    schemaDiagram = startSchemaDiagram(byId, (connection, signal) => query('schema', {connection}, signal),
        (tab, table) => {
            const profile = profiles.get(tab.connection);
            if (profile) selectTable(profile.id, profile.schema, table);
        }, openSchema, inspectEntity);
    byId('databaseSchemaToggle').onclick = () => {
        const preferred = activeTab?.connection ?? currentConnection ?? lastDiagram?.connection;
        openSchema(profiles.has(preferred) ? preferred : sortedProfiles()[0]?.id);
    };
    picker.onchange = () => {
        showConnection(profiles.get(picker.value));
        writeDatabaseUrl();
    };
    findTable.oninput = filterTables;
    byId('databaseRetryTables').onclick = () => loadTables(profiles.get(currentConnection), true);
    startConnectionMenu();
    byId('databaseRefreshConnections').onclick = () => loadConnections(true);
    connectionForm = startConnectionForm();
    rowEditor = startRowEditor(query, () => {
        if (history.state?.databaseForm) history.back();
        else writeDatabaseUrl(currentDatabaseParams(), true);
    }, (tab, action, same) => {
        if (action !== 'insert') tab.selectedId = undefined;
        if (same) writeDatabaseUrl(currentDatabaseParams(), true);
        if (tab === selected && !document.querySelector('#databaseRowDialog[open]')) loadRows(tab.page);
        else tab.rowsNeedRefresh = true;
        notify(action === 'delete' ? 'Row deleted.' : action === 'edit' ? 'Row saved.' : 'Row inserted.');
    });
    for (const action of rowActions) {
        const name = action[0].toUpperCase() + action.slice(1);
        byId('database' + name + 'Row').onclick = () => {
            const id = action === 'insert' ? undefined : selected.selectedId;
            const params = currentDatabaseParams();
            delete params.id;
            params.action = action;
            if (id !== undefined) params.id = id;
            writeDatabaseUrl(params, false, true);
            rowEditor.show(selected, action, id);
        };
    }
    addEventListener('popstate', () => {
        if (catalogLoaded) restoreDatabaseUrl();
    });
    refreshIcons(byId('workspaceDatabase'));
    refreshIcons(document.querySelector('.databaseWorkbenchBar'));
    filterToggle.onclick = () => {
        setFiltersOpen(filters.hidden);
        if (!filters.hidden && !filterRows.children.length) appendFilter().focus();
    };
    addFilter.onclick = () => appendFilter().focus();
    filters.onsubmit = event => {
        event.preventDefault();
        selected.filters = [...filterRows.children].map(row => {
            const [column, operator, value] = row.children;
            return {column:column.value, operator:operator.value, value:value.hidden ? '' : value.value};
        });
        filterCount();
        loadRows(1);
    };
    byId('databaseClearFilters').onclick = () => {
        filterRows.replaceChildren();
        filters.requestSubmit();
    };
    findRow.oninput = () => {
        if (!selected) return;
        selected.rowSearch = findRow.value;
        filterVisibleRows(selected);
    };
    function changeTableMode(mode) {
        if (!selected || selected.mode === mode) return;
        if (!grid.hidden && !byId('databaseTablePreview').hidden) {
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
    byId('databaseRowsMode').onclick = () => {
        changeTableMode('rows');
        queryEditor.showPreview();
    };
    byId('databaseColumnsMode').onclick = () => changeTableMode('columns');
    byId('databaseRetryRows').onclick = () => loadRows(selected.requestedPage);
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
