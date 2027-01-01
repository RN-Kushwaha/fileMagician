import { chunkData } from './database-tools.js';
import { textEditor, binaryEditor, references } from './rich-values.js';
import { byId } from '../../../Shared/Scripts/api.js';
import { hidePanel, showPanel } from '../../../Shared/Scripts/panels.js';
import { cancelExit } from '../../../Shared/Scripts/overlay-motion.js';

export const rowActions = ['insert', 'edit', 'duplicate', 'delete'];
const titles = {insert:'Insert row', edit:'Edit row', duplicate:'Duplicate row', delete:'Delete row'};
const submitLabels = {insert:'Insert row', edit:'Save changes', duplicate:'Insert duplicate', delete:'Delete row'};

function element(tag, text) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    return node;
}

export function startRowEditor(request, cancel, saved, stage) {
    const dialog = byId('dbRowDialog');
    const form = byId('dbRowForm');
    const fields = byId('dbRowFields');
    const status = byId('dbRowFeedback');
    const submit = byId('dbSaveRow');
    let active;

    function dismiss() {
        active?.controller.abort();
        active = undefined;
        if (dialog.classList.contains('inlinePanel')) hidePanel(dialog);
        else if (dialog.open) {
            dialog.close();
            dialog.hidden = true;
        }
        fields.replaceChildren();
        status.textContent = '';
    }

    function close() {
        if (active?.saving) return;
        const skipNavigation = active?.bulk || active?.cell;
        dismiss();
        if (!skipNavigation) cancel();
    }

    function renderField(column, index, action, bulk, draft, cell) {
        const row = element('div');
        row.className = 'dbRowField';
        const id = 'dbRowValue' + index;
        const label = element('label', column.name);
        if (cell) label.classList.add('visuallyHidden');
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
        if (source || bulk) options.push(new Option(action === 'edit' ? 'Keep current' : 'Copy source', 'keep'));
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
        if (draft) {
            mode.value = draft.mode;
            if (draft.mode === 'value') input.value = draft.value;
        }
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
        const binary = !cell && !bulk && column.binary ? binaryEditor(row,mode,column,active,request) : null;
        if (!cell && !bulk && !column.binary) textEditor(row,input,column);
        const change = () => mode.disabled || (mode.value === 'keep' && !draft) ? undefined
            : {name:column.name, mode:mode.value, ...(mode.value === 'value' ? {value:input.value} : mode.value==='binary'?{value:binary?.()}:{})};
        return {row, change, name:column.name,input:column.binary?null:input};
    }

    async function show(tab, action, id, batch, cell) {
        if (active?.saving) return;
        dismiss();
        fields.inert = false;
        const controller = new AbortController();
        const staged = action === 'edit' && (!!cell || !!batch);
        const session = active = {tab, action, id, controller, saving:false, bulk:!!batch, cell, staged};
        const {signal} = controller;
        const target = {connection:tab.connection, table:tab.table, action};
        if (batch) target.batch = JSON.stringify(batch.map(id => ({id})));
        else if (action !== 'insert') target.id = id;
        byId('dbRowTitle').textContent = cell ? `Edit ${cell.column}`
            : batch ? (action === 'delete' ? 'Delete selected rows' : 'Bulk edit rows') : titles[action];
        byId('dbRowContext').textContent = tab.schema + ' / ' + tab.table + (batch ? ' · ' + batch.length + ' rows' : id === undefined ? '' : ' · Key ' + id);
        status.classList.remove('databaseError');
        status.textContent = 'Loading row…';
        submit.disabled = true;
        submit.classList.toggle('danger', action === 'delete');
        submit.classList.toggle('primary', action !== 'delete');
        submit.textContent = staged ? 'Stage edit' : batch && action === 'delete' ? 'Delete ' + batch.length + ' rows' : submitLabels[action];
        const compact = action === 'delete' || !!cell;
        dialog.classList.toggle('drawer', !compact);
        dialog.classList.toggle('inlinePanel', compact);
        dialog.classList.toggle('compactFormPanel', compact);
        dialog.classList.toggle('databaseCellEditor', !!cell);
        const trigger = batch && !compact ? 'dbBulkEdit' : 'db' + action[0].toUpperCase() + action.slice(1) + 'Row';
        if (compact) showPanel(dialog, cell?.anchor ?? byId(trigger));
        else {
            cancelExit(dialog);
            dialog.inert = false;
            dialog.style.removeProperty('top');
            dialog.style.removeProperty('left');
            dialog.hidden = false;
            dialog.showModal();
        }

        try {
            const data = await request('rowForm', target, signal);
            if (signal.aborted) return;
            session.target = batch ? {...target, batch:JSON.stringify(data.rows)} : {...target, revision:data.revision ?? ''};
            if (action === 'delete') {
                fields.append(element('p', batch ? 'Permanently delete all ' + batch.length + ' selected rows?' : 'Delete this row? This change is permanent.'));
                session.changes = () => [];
            } else {
                if (batch && !cell) fields.append(element('p', 'Changes apply to every selected row.'));
                const columns = cell ? data.columns.filter(column => column.name === cell.column) : data.columns;
                if (cell && (!columns.length || columns[0].auto || columns[0].generated || columns[0].binary)) {
                    throw new Error('This column cannot be edited from the grid.');
                }
                const drafts = cell && !batch ? tab.cellDraft?.get(id)?.changes : null;
                const inputs = columns.map((column, index) => renderField(column, index, action, batch, drafts?.get(column.name), cell));
                fields.append(...inputs.map(({row}) => row));
                if (!batch && !cell) references(session,request,inputs).catch(error=>{
                    if (!signal.aborted && !session.saving) status.textContent = 'Lookup unavailable · '+error.message;
                });
                session.changes = () => inputs.flatMap(({change}) => change?.() ?? []);
                if (cell) {
                    const bottom = dialog.getBoundingClientRect().bottom;
                    if (bottom > innerHeight - 8) {
                        dialog.style.top = Math.max(8, innerHeight - dialog.offsetHeight - 8) + 'px';
                    }
                    const input = fields.querySelector('textarea');
                    if (input) {
                        input.focus({preventScroll:true});
                        input.select();
                        input.onkeydown = event => {
                            if (event.key !== 'Enter' || event.isComposing || event.shiftKey) return;
                            if (input.rows > 1 && !event.ctrlKey && !event.metaKey) return;
                            event.preventDefault();
                            form.requestSubmit(submit);
                        };
                    }
                }
            }
            session.rows = batch ? data.rows : [{id, revision:data.revision}];
            submit.disabled = false;
            status.textContent = '';
        } catch (error) {
            if (signal.aborted) return;
            status.classList.add('databaseError');
            status.textContent = error.message;
        }
    }

    byId('dbCloseRow').onclick = close;
    byId('dbCancelRow').onclick = close;
    form.oninput = () => { if (active) active.dirty = true; };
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
            status.textContent = 'Change at least one field first.';
            return;
        }
        session.saving = true;
        submit.disabled = true;
        status.classList.remove('databaseError');
        status.textContent = 'Saving…';
        fields.inert = true;
        try {
            if (session.staged) {
                stage(session.tab, session.rows, changes);
                dismiss();
                return;
            }
            const files = changes.filter(change=>change.value instanceof File);
            if (files.length>1) throw new Error('Save one large binary replacement at a time.');
            if (files.length) {
                const [{name:column,value:file}] = files;
                const {connection} = session.target;
                const {transfer} = await request('startUpload',{connection,size:file.size});
                try {
                    let offset = 0;
                    while (offset<file.size) {
                        const chunk = await chunkData(file.slice(offset,offset+524288));
                        offset = (await request('uploadChunk',{connection,transfer,offset,chunk})).offset;
                        status.textContent = 'Uploading · '+Math.round(offset/file.size*100)+'%';
                    }
                    status.textContent = 'Saving row…';
                    await request('writeBlob',{...session.target,transfer,column,changes:JSON.stringify(changes.filter(c=>c!==files[0]))});
                } catch (error) {
                    request('cancelTransfer',{connection,transfer}).catch(()=>{ /* Expires automatically. */ });
                    throw error;
                }
            } else await request('rowWrite', {...session.target, changes:JSON.stringify(changes)});
            const same = active === session;
            if (same) dismiss();
            saved(session.tab, session.action, same, session.target.batch !== undefined);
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
    return {show, dismiss, hasDraft:() => !!active?.dirty};
}
