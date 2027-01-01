import { createElement, ChevronUp, ChevronDown, Columns3, X } from 'lucide';
import { iconButton } from './iconButton.js';
import { showPanel, hidePanel } from './panels.js';

function element(tag, text = '') {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
}

export function tableLink(text,action) {
    const button = element('button',text);
    button.type = 'button';
    button.className = 'listLink';
    button.onclick = action;
    return button;
}

export function tableRow(...cells) {
    const row = element('tr');
    for (const cell of cells) row.insertCell().append(cell ?? '');
    return row;
}

// Each column is [heading, sort key or null, initial width, minimum width].
// Data loading stays with the caller so paginated views can sort on the server.
export function listTable({id, label, tools, columns, sort, direction = 'asc', onSort,
    storageKey = 'fileMagician.columns.' + id, resetButton, table = element('table'), flex = 0}) {
    const scroll = element('div');
    scroll.className = 'listScroll';
    scroll.tabIndex = 0;
    scroll.setAttribute('role','region');
    scroll.setAttribute('aria-label',label);
    table.setAttribute('aria-label',label);
    const group = element('colgroup');
    const cols = columns.map(() => element('col'));
    group.append(...cols);
    const bodyRows = table.tBodies[0] || element('tbody');
    table.replaceChildren(group,bodyRows);
    const header = table.createTHead().insertRow();
    if (table.parentElement) table.before(scroll);
    scroll.append(table);

    const widths = columns.map(([, , width]) => width);
    const hidden = new Set();
    let fixedWidths = false;
    try {
        const saved = JSON.parse(localStorage.getItem(storageKey));
        if (saved?.widths?.length === columns.length && Array.isArray(saved.widths)) {
            for (const [index, [, key, width, minimum = width]] of columns.entries()) {
                if (Number.isFinite(saved.widths[index])) widths[index] = Math.max(minimum, Math.min(saved.widths[index],1600));
                if (key && index !== flex && Array.isArray(saved.hidden) && saved.hidden.includes(key)) hidden.add(key);
            }
            fixedWidths = saved.fixed === true;
        }
    } catch { /* Use defaults when storage is unavailable. */ }

    function save() {
        try { localStorage.setItem(storageKey,JSON.stringify({widths,fixed:fixedWidths,hidden:[...hidden]})); }
        catch { /* Keep preferences for this visit. */ }
    }
    function applyWidths() {
        let total = 0;
        cols.forEach((col,index) => {
            if (!col.hidden) total += widths[index];
            col.style.width = index === flex && !fixedWidths ? '' : widths[index] + 'px';
        });
        table.style.minWidth = total + 'px';
        table.style.width = fixedWidths ? table.style.minWidth : '';
    }
    function applyColumns() {
        columns.forEach(([,key],index) => {
            cols[index].hidden = header.cells[index].hidden = hidden.has(key);
        });
        for (const row of bodyRows.rows) {
            if (row.cells.length === 1) row.cells[0].colSpan = columns.length - hidden.size;
            else for (const cell of row.cells) cell.hidden = cols[cell.cellIndex].hidden;
        }
        applyWidths();
    }
    function reset(visibility = true) {
        widths.splice(0,widths.length,...columns.map(([, ,width]) => width));
        fixedWidths = false;
        if (visibility) hidden.clear();
        try { localStorage.removeItem(storageKey); } catch { /* Reset the current view. */ }
        if (hidden.size) save();
        applyColumns();
        scroll.scrollLeft = 0;
    }
    if (resetButton) resetButton.onclick = () => reset(false);
    let picker;
    const choose = iconButton('Choose columns',Columns3,() => {
        if (picker) return hidePanel(picker);
        const dialog = element('dialog');
        dialog.className = 'inlinePanel compactFormPanel columnPicker';
        dialog.setAttribute('aria-label','Choose columns');
        const title = element('header');
        title.append(element('h2','Visible columns'),iconButton('Close',X,() => hidePanel(dialog)));
        const options = element('div');
        options.className = 'options';
        for (const [index,[name,key]] of columns.entries()) {
            if (!key) continue;
            const option = element('label');
            const check = element('input');
            check.type = 'checkbox';
            check.checked = !hidden.has(key);
            check.disabled = index === flex;
            check.onchange = () => {
                if (check.checked) hidden.delete(key);
                else hidden.add(key);
                applyColumns();
                save();
            };
            option.append(check,name);
            if (check.disabled) option.append(element('small','Always visible'));
            options.append(option);
        }
        const restore = element('button','Reset columns');
        restore.className = 'compactButton';
        restore.onclick = () => { reset(); hidePanel(dialog); };
        options.append(restore);
        dialog.append(title,options);
        document.body.append(dialog);
        picker = dialog;
        dialog.addEventListener('closing',() => {
            picker = null;
            choose.setAttribute('aria-expanded','false');
        });
        dialog.onclose = () => dialog.remove();
        choose.setAttribute('aria-expanded','true');
        showPanel(dialog,choose);
        title.querySelector('button').focus({preventScroll:true});
    });
    choose.setAttribute('aria-expanded','false');
    choose.setAttribute('aria-haspopup','dialog');
    tools.append(choose);

    function fitWidth(index) {
        // Measure the header and visible records at their intrinsic widths.
        // Expanded comparison and restore rows span the table and are excluded.
        const measurement = element('table');
        measurement.className = 'listColumnMeasure';
        measurement.inert = true;
        measurement.setAttribute('aria-hidden', 'true');
        measurement.createTHead().insertRow().append(header.cells[index].cloneNode(true));
        const body = measurement.createTBody();
        for (const row of bodyRows.rows) {
            if (row.cells.length !== columns.length) continue;
            body.insertRow().append(row.cells[index].cloneNode(true));
        }
        scroll.append(measurement);
        const width = Math.ceil(measurement.getBoundingClientRect().width);
        measurement.remove();
        return width;
    }

    for (const [index, [label, key, width, minimum = width]] of columns.entries()) {
        const heading = element('th');
        heading.scope = 'col';
        header.append(heading);
        if (label instanceof Node) {
            heading.append(label);
            continue;
        }
        const grip = element('button');
        grip.type = 'button';
        grip.className = 'listColumnGrip';
        grip.setAttribute('aria-label', 'Resize ' + label + ' column');
        grip.title = 'Drag to resize. Double-click or press Enter to fit the current page.';
        function resize(width) {
            if (!fixedWidths) {
                widths[flex] = Math.round(header.cells[flex].getBoundingClientRect().width);
                fixedWidths = true;
            }
            widths[index] = Math.max(minimum, Math.min(1600, Math.round(width)));
            applyWidths();
        }
        grip.onpointerdown = event => {
            if (event.button !== 0) return;
            const left = event.clientX;
            const width = heading.getBoundingClientRect().width;
            grip.setPointerCapture(event.pointerId);
            const move = next => resize(width + next.clientX - left);
            grip.addEventListener('pointermove', move);
            grip.addEventListener('lostpointercapture', () => {
                grip.removeEventListener('pointermove', move);
                save();
            }, {once:true});
        };
        const fit = () => {
            resize(fitWidth(index));
            save();
        };
        grip.ondblclick = fit;
        grip.onkeydown = event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                fit();
                return;
            }
            if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
            event.preventDefault();
            resize(heading.getBoundingClientRect().width + (event.key === 'ArrowRight' ? 16 : -16));
            save();
        };
        if (key) {
            const button = element('button',label);
            button.type = 'button';
            button.className = 'listSort';
            button.onclick = () => {
                direction = sort === key && direction === 'asc' ? 'desc' : 'asc';
                sort = key;
                onSort(key);
            };
            heading.append(button);
        } else heading.append(label);
        heading.append(grip);
    }

    function render(rows,empty) {
        for (const [index,[name,key]] of columns.entries()) {
            if (!key) continue;
            const heading = header.cells[index];
            const button = heading.firstElementChild;
            button.textContent = name;
            heading.removeAttribute('aria-sort');
            if (key === sort) {
                heading.setAttribute('aria-sort',direction === 'asc' ? 'ascending' : 'descending');
                button.append(createElement(direction === 'asc' ? ChevronUp : ChevronDown,{'aria-hidden':'true'}));
            }
        }
        bodyRows.replaceChildren(...rows);
        if (!rows.length && empty) bodyRows.append(tableRow(element('p',empty)));
        applyColumns();
    }
    render([]);
    return {scroll,render,get order() { return {sort,direction}; }, get visible() { return columns.length - hidden.size; }};
}

// For bounded collections already returned in full, filter and order before paging.
export function localTable({host,label,columns,filter,render,search,sort,direction,empty,extraKeys = []}) {
    const tools = element('div');
    tools.className = 'toolbar listTools';
    if (!search) {
        search = element('input');
        search.type = 'search';
        search.placeholder = 'Search ' + label.toLowerCase();
        search.setAttribute('aria-label',search.placeholder);
        tools.append(search);
    }
    const select = element('select');
    select.setAttribute('aria-label','Filter by ' + filter[1]);
    tools.append(select);
    const grid = listTable({id:host.id,label,columns,tools,sort,direction,onSort:restart});
    const pager = element('div');
    pager.className = 'toolbar';
    const previous = element('button','Previous');
    const next = element('button','Next');
    previous.type = next.type = 'button';
    const count = element('small');
    count.setAttribute('aria-live','polite');
    pager.append(previous,count,next);
    const blank = empty instanceof HTMLElement ? empty : null;
    host.replaceChildren(tools,grid.scroll,pager);
    if (blank) host.append(blank);
    const keys = columns.map(([,key]) => key).filter(Boolean).concat(extraKeys);
    const compare = new Intl.Collator(undefined,{numeric:true,sensitivity:'base'}).compare;
    let records = [], page = 0;
    function display() {
        const term = search.value.trim().toLowerCase();
        const {sort,direction} = grid.order;
        const matches = records.filter(item => (!select.value || String(item[filter[0]]) === select.value)
            && (!term || keys.some(key => String(item[key] ?? '').toLowerCase().includes(term))));
        if (sort) matches.sort((a,b) => compare(a[sort],b[sort]) * (direction === 'desc' ? -1 : 1));
        page = Math.min(page,Math.max(0,Math.ceil(matches.length / 25) - 1));
        const start = page * 25;
        const filtered = !!(records.length || term || select.value);
        if (blank) blank.hidden = filtered;
        grid.render(matches.slice(start,start + 25).map(render),filtered ? 'No matches. Try another search or filter.' : blank ? '' : empty);
        pager.hidden = matches.length <= 25;
        previous.disabled = page === 0;
        next.disabled = start + 25 >= matches.length;
        count.textContent = (start + 1) + '–' + Math.min(start + 25,matches.length) + ' of ' + matches.length;
    }
    function restart() { page = 0; display(); }
    search.addEventListener('input',restart);
    select.onchange = restart;
    previous.onclick = () => { page--; display(); };
    next.onclick = () => { page++; display(); };
    return items => {
        records = items;
        const current = select.value;
        const values = [...new Set(items.map(item => String(item[filter[0]])))].sort(compare);
        select.replaceChildren(new Option('All ' + filter[1],''),...values.map(value => new Option(value,value)));
        if (values.includes(current)) select.value = current;
        display();
    };
}
