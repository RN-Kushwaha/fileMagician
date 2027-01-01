export function node(parent,tag,text='',css='') {
    const el = document.createElement(tag);
    if (text!=='') el.textContent = text;
    if (css) el.className = css;
    parent.append(el);
    return el;
}

export const line = parent => node(parent,'div','','dbRule');
export const hint = (parent,text) => node(parent,'p',text,'dbStatus');

export function section(parent,title,open=true) {
    const box = node(parent,'details');
    box.open = open;
    node(box,'summary',title);
    return box;
}

export function action(parent,title,handler,primary=false) {
    const button = node(parent,'button',title,primary?'compactButton primary':'compactButton');
    button.type = 'button';
    button.onclick = handler;
    return button;
}

export function options(select,items,current) {
    select.replaceChildren(...items.map(item=>Array.isArray(item) ? new Option(...item) : new Option(item,item)));
    if (current!==undefined && [...select.options].some(item=>item.value===current)) select.value = current;
}

export function field(parent,title,items,value) {
    const label = node(parent,'label',title);
    const input = node(label,Array.isArray(items)?'select':items==='textarea'?'textarea':'input');
    input.setAttribute('aria-label',title);
    if (Array.isArray(items)) options(input,items,value);
    else {
        if (items!=='textarea') input.type = items;
        if (value!==undefined) input.value = value;
        input.autocomplete = items==='password'?'new-password':'off';
        input.spellcheck = false;
    }
    return input;
}

export function grid(parent,headings,rows,empty='No matching records.') {
    if (!rows.length) return hint(parent,empty);
    const wrap = node(parent,'div','','dbGrid');
    wrap.tabIndex = 0;
    const table = node(wrap,'table');
    const header = table.createTHead().insertRow();
    for (const heading of headings) node(header,'th',heading).scope = 'col';
    const body = table.createTBody();
    for (const values of rows) {
        const tr = body.insertRow();
        for (const value of values) {
            const cell = tr.insertCell();
            cell.textContent = value ?? '—';
            cell.title = cell.textContent;
        }
    }
    return wrap;
}

export function records(parent,items,empty) {
    const keys = [...new Set(items.flatMap(item=>Object.keys(item)))];
    return grid(parent,keys.map(key=>key.replaceAll('_',' ').replace(/^./,c=>c.toUpperCase())),
        items.map(item=>keys.map(key=>item[key])),empty);
}
