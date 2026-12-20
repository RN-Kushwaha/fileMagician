import { byId } from '../Shared/js/api.js';

export const rowActions = ['insert', 'edit', 'duplicate', 'delete'];
const titles = {insert:'Insert row', edit:'Edit row', duplicate:'Duplicate row', delete:'Delete row'};
const submitLabels = {insert:'Insert row', edit:'Save changes', duplicate:'Insert duplicate', delete:'Delete row'};

function element(tag, text) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    return node;
}

export function startRowEditor(request, cancel, saved) {
    const dialog = byId('databaseRowDialog');
    const form = byId('databaseRowForm');
    const fields = byId('databaseRowFields');
    const status = byId('databaseRowFeedback');
    const submit = byId('databaseSaveRow');
    let active;

    function dismiss() {
        active?.controller.abort();
        active = undefined;
        if (dialog.open) dialog.close();
        fields.replaceChildren();
        status.textContent = '';
    }

    function close() {
        if (active?.saving) return;
        dismiss();
        cancel();
    }

    function renderField(column, index, action) {
        const row = element('div');
        row.className = 'databaseRowField';
        const id = 'databaseRowValue' + index;
        const label = element('label', column.name);
        label.htmlFor = id;
        const type = element('small', column.label);
        label.append(type);
        row.append(label);
        if (column.auto || column.generated) {
            label.removeAttribute('for');
            row.append(element('span', column.auto ? 'Auto increment' : 'Generated column'));
            return {row};
        }

        const mode = element('select');
        mode.setAttribute('aria-label', 'Value mode for ' + column.name);
        const options = [];
        const source = action === 'edit' || (action === 'duplicate' && !column.primary);
        if (source) options.push(new Option(action === 'edit' ? 'Keep current' : 'Copy source', 'keep'));
        if (column.hasDefault) options.push(new Option('Use default', 'default'));
        if (column.nullable) options.push(new Option('NULL', 'null'));
        if (!column.binary) options.push(new Option('Value', 'value'));
        mode.replaceChildren(...options);
        const input = element('textarea');
        input.rows = column.type.includes('text') || column.type === 'json' || column.value?.includes('\n') ? 3 : 1;
        input.id = id;
        input.spellcheck = false;
        input.autocomplete = 'off';
        input.value = source ? column.value ?? '' : '';
        input.placeholder = source && column.large ? 'Stored value exceeds the editor limit' : source && column.value === null ? 'NULL' : '';
        mode.disabled = !options.length;
        label.htmlFor = column.binary ? id + 'Mode' : id;
        mode.id = id + 'Mode';
        function syncMode() {
            input.readOnly = mode.value === 'null';
        }
        mode.onchange = syncMode;
        input.oninput = () => { mode.value = 'value'; };
        syncMode();
        row.append(mode);
        if (!column.binary) row.append(input);
        else row.append(element('span', 'Binary value'));
        const change = () => mode.disabled || mode.value === 'keep' ? undefined
            : {name:column.name, mode:mode.value, ...(mode.value === 'value' ? {value:input.value} : {})};
        return {row, change};
    }

    async function show(tab, action, id) {
        dismiss();
        fields.inert = false;
        const controller = new AbortController();
        const session = active = {tab, action, id, controller, saving:false};
        const {signal} = controller;
        const target = {connection:tab.connection, table:tab.table, action};
        if (action !== 'insert') target.id = id;
        byId('databaseRowTitle').textContent = titles[action];
        byId('databaseRowContext').textContent = tab.schema + ' / ' + tab.table + (id === undefined ? '' : ' · Key ' + id);
        status.classList.remove('databaseError');
        status.textContent = 'Loading row…';
        submit.disabled = true;
        submit.classList.toggle('danger', action === 'delete');
        submit.classList.toggle('primary', action !== 'delete');
        submit.textContent = submitLabels[action];
        dialog.showModal();

        try {
            const data = await request('rowForm', target, signal);
            if (signal.aborted) return;
            session.target = {...target, revision:data.revision ?? ''};
            if (action === 'delete') {
                fields.append(element('p', 'Delete this row? This change is permanent.'));
                session.changes = () => [];
            } else {
                const inputs = data.columns.map((column, index) => renderField(column, index, action));
                fields.append(...inputs.map(({row}) => row));
                session.changes = () => inputs.flatMap(({change}) => change?.() ?? []);
            }
            submit.disabled = false;
            status.textContent = '';
        } catch (error) {
            if (signal.aborted) return;
            status.classList.add('databaseError');
            status.textContent = error.message;
        }
    }

    byId('databaseCloseRow').onclick = close;
    byId('databaseCancelRow').onclick = close;
    dialog.oncancel = event => {
        event.preventDefault();
        close();
    };
    form.onsubmit = async event => {
        event.preventDefault();
        const session = active;
        if (!session?.target || session.saving) return;
        const changes = session.changes();
        if (session.action === 'edit' && !changes.length) {
            status.classList.add('databaseError');
            status.textContent = 'Change at least one field before saving.';
            return;
        }
        session.saving = true;
        submit.disabled = true;
        status.classList.remove('databaseError');
        status.textContent = 'Saving…';
        fields.inert = true;
        try {
            await request('rowWrite', {...session.target, changes:JSON.stringify(changes)});
            const same = active === session;
            if (same) dismiss();
            saved(session.tab, session.action, same);
        } catch (error) {
            if (active !== session) return;
            status.classList.add('databaseError');
            status.textContent = error.message;
        } finally {
            if (!active || active === session) fields.inert = false;
            if (active === session) {
                session.saving = false;
                submit.disabled = false;
            }
        }
    };
    return {show, dismiss};
}
