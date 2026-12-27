/**
 * Paginate a matrix without building an entire spreadsheet in the DOM. Keep
 * cell values as text, including leading zeroes and embedded line breaks.
 */
export function grid(container, rows, changed) {
    const bar = document.createElement('div');
    bar.className = 'toolbar gridBar toolbarControls';
    const area = document.createElement('div');
    area.className = 'gridScroll';
    const count = document.createElement('small');
    const pageSize = 50;
    let page = 0;
    let columns = rows.reduce((max, row) => Math.max(max, row.length), 1);
    const button = (label, onclick) => {
        const element = document.createElement('button');
        element.type = 'button';
        element.textContent = label;
        element.onclick = onclick;
        bar.append(element);
        return element;
    };
    const previous = button('Previous', () => { page--; render(); });
    const next = button('Next', () => { page++; render(); });
    bar.append(count);
    let addRow, addColumn;
    if (changed) {
        addRow = button('+ Row', () => {
            rows.push(Array(columns).fill(''));
            page = Math.floor((rows.length - 1) / pageSize);
            changed();
            render();
        });
        addColumn = button('+ Column', () => {
            columns++;
            for (const row of rows) while (row.length < columns) row.push('');
            changed();
            render();
        });
    }
    function render() {
        if (changed) {
            addRow.disabled = rows.length >= 5000;
            addColumn.disabled = columns >= 128;
        }
        const start = page * pageSize;
        previous.disabled = !page;
        next.disabled = start + pageSize >= rows.length;
        count.textContent = (rows.length ? start + 1 : 0) + '–' + Math.min(rows.length, start + pageSize) + ' of ' + rows.length;
        const table = document.createElement('table');
        const header = table.createTHead().insertRow();
        header.insertCell().textContent = '#';
        for (let col = 0; col < columns; col++) {
            const letter = n => String.fromCharCode(65 + n);
            header.insertCell().textContent = (col >= 26 ? letter(Math.floor(col / 26) - 1) : '') + letter(col % 26);
        }
        const body = table.createTBody();
        rows.slice(start, start + pageSize).forEach((row, index) => {
            const tr = body.insertRow();
            tr.insertCell().textContent = start + index + 1;
            for (let col = 0; col < columns; col++) {
                const cell = tr.insertCell();
                if (!changed) { cell.textContent = row[col] ?? ''; continue; }
                const field = document.createElement('textarea');
                field.rows = 1;
                field.value = row[col] ?? '';
                field.setAttribute('aria-label', header.cells[col + 1].textContent + (start + index + 1));
                field.oninput = () => {
                    while (row.length <= col) row.push('');
                    row[col] = field.value;
                    changed();
                };
                cell.append(field);
            }
        });
        area.replaceChildren(table);
    }
    container.replaceChildren(bar, area);
    render();
}
