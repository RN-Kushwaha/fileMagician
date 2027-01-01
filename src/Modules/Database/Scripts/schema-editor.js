import { byId } from '../../../Shared/Scripts/api.js';

function listItem(text, remove, label) {
    const item = document.createElement('li');
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = 'Remove';
    button.setAttribute('aria-label', label);
    button.className = 'compactButton';
    button.onclick = remove;
    item.append(document.createTextNode(text), button);
    return item;
}

function describe(change) {
    switch (change.kind) {
        case 'addColumn': return 'Add column ' + change.name + ' · ' + change.type;
        case 'renameColumn': return 'Rename column ' + change.name + ' → ' + change.target;
        case 'dropColumn': return 'Drop column ' + change.name;
        case 'addIndex': return 'Add ' + change.type + ' ' + change.name + ' (' + change.columns.join(', ') + ')';
        case 'renameIndex': return 'Rename index ' + change.name + ' → ' + change.target;
        default: return 'Drop index ' + change.name;
    }
}

export function startSchemaEditor(request, applied) {
    const panel = byId('dbSchemaEditor');
    const form = byId('dbSchemaStage');
    const kind = byId('dbSchemaKind');
    const name = byId('dbSchemaName');
    const source = byId('dbSchemaSource');
    const sourceField = byId('dbSchemaSourceField');
    const type = byId('dbSchemaType');
    const nameField = byId('dbSchemaNameField');
    const typeField = byId('dbSchemaTypeField');
    const indexField = byId('dbIndexColumns');
    const indexColumn = byId('dbIndexColumn');
    const indexOrder = byId('dbIndexColumnOrder');
    const addIndexColumn = byId('dbAddIndexColumn');
    const stage = byId('dbStageChange');
    const review = byId('dbReviewSchema');
    const previewPanel = byId('dbSchemaReview');
    const apply = byId('dbApplySchema');
    const discard = byId('dbDiscardSchema');
    const count = byId('dbSchemaCount');
    const list = byId('dbSchemaChanges');
    const status = byId('dbSchemaStatus');
    const batches = new WeakMap();
    const stagedBatches = new Set();
    let active;
    let indexParts = [];

    function message(text, error = false) {
        status.textContent = text;
        status.classList.toggle('databaseError', error);
    }

    function updateForm() {
        const {data, changes, pending} = active;
        const action = kind.value;
        const addingIndex = action === 'addIndex';
        const addingColumn = action === 'addColumn';
        const renaming = action.startsWith('rename');
        const isIndex = action.endsWith('Index');
        const usesSource = !addingIndex && !addingColumn;
        const types = addingIndex ? [['index', 'Index'], ['unique', 'Unique index'], ['primary', 'Primary key']]
            : data.columnTypes.map(value => [value, value]);
        if (addingIndex && data.driver === 'sqlite') types.pop();
        const lastType = type.value;
        type.replaceChildren(...types.map(([value, label]) => new Option(label, value)));
        if (types.some(([value]) => value === lastType)) type.value = lastType;
        const primary = addingIndex && type.value === 'primary';
        const sources = (isIndex ? data.indexes : data.columns)
            .filter(item => !isIndex || (!item.locked && !(action === 'renameIndex' && (item.primary || item.simple === false))))
            .map(item => item.name).filter(value =>
            !(action === 'renameIndex' && value === 'PRIMARY') &&
            !changes.some(change => change.name === value && change.kind.endsWith(isIndex ? 'Index' : 'Column') && !change.kind.startsWith('add')));
        const lastSource = source.value;
        source.replaceChildren(...sources.map(value => new Option(value, value)));
        if (sources.includes(lastSource)) source.value = lastSource;
        sourceField.querySelector('span').textContent = isIndex ? 'Index' : 'Column';
        sourceField.hidden = !usesSource;
        typeField.hidden = !addingColumn && !addingIndex;
        nameField.hidden = !(renaming || addingColumn || (addingIndex && !primary));
        name.required = !nameField.hidden;
        indexField.hidden = !addingIndex;
        const available = data.columns.map(column => {
            const change = changes.find(entry => entry.name === column.name && ['renameColumn', 'dropColumn'].includes(entry.kind));
            return change?.kind === 'dropColumn' ? null : change?.target ?? column.name;
        }).filter(value => value !== null);
        available.push(...changes.filter(change => change.kind === 'addColumn').map(change => change.name));
        indexParts = indexParts.filter(value => available.includes(value));
        indexColumn.replaceChildren(...available.filter(value => !indexParts.includes(value)).map(value => new Option(value, value)));
        indexOrder.replaceChildren(...indexParts.map((value, position) => listItem(value, () => {
            indexParts.splice(position, 1);
            updateForm();
        }, 'Remove index column ' + value)));
        addIndexColumn.disabled = !indexColumn.options.length || indexParts.length >= 16;
        stage.disabled = !!pending || changes.length >= 32 || (usesSource && !sources.length) || (addingIndex && !indexParts.length);
    }

    function paint() {
        if (!active) return;
        const {data, revision, changes, pending, preview} = active;
        const stale = changes.length > 0 && revision !== data.revision;
        count.textContent = changes.length ? '· ' + changes.length : '';
        list.replaceChildren(...changes.map((change, index) => listItem(describe(change), () => {
            if (active.pending) return;
            active.changes.splice(index, 1);
            invalidate();
        }, 'Remove change ' + (index + 1))));
        form.inert = list.inert = !!pending;
        review.disabled = !changes.length || !!pending || stale;
        discard.disabled = !changes.length || !!pending;
        previewPanel.hidden = !preview || stale;
        byId('dbSchemaSql').textContent = preview?.sql ?? '';
        byId('dbSchemaWarning').textContent = changes.some(change => change.kind === 'dropColumn')
            ? 'Applying this batch permanently deletes data in dropped columns.'
            : 'Applying this batch changes the table immediately.';
        apply.disabled = !!pending || !preview || stale;
        if (stale && !pending) message('Table structure changed. Discard the staged batch and start again.', true);
        updateForm();
    }

    function invalidate() {
        active.preview = undefined;
        if (active.changes.length) stagedBatches.add(active);
        else {
            stagedBatches.delete(active);
            active.revision = active.data.revision;
        }
        message('');
        paint();
    }

    kind.onchange = () => {
        name.value = '';
        indexParts = [];
        updateForm();
    };
    type.onchange = updateForm;
    addIndexColumn.onclick = () => {
        indexParts.push(indexColumn.value);
        updateForm();
    };
    form.onsubmit = event => {
        event.preventDefault();
        if (stage.disabled) return;
        const action = kind.value;
        const change = {kind:action, name:name.value.trim()};
        if (action === 'addColumn') change.type = type.value;
        else if (action === 'addIndex') {
            change.type = type.value;
            if (change.type === 'primary') change.name = 'PRIMARY';
            change.columns = [...indexParts];
        } else {
            if (action.startsWith('rename')) change.target = change.name;
            change.name = source.value;
        }
        if (!change.name || (action.startsWith('rename') && !change.target)) {
            message('Enter a name for this change.', true);
            return;
        }
        active.changes.push(change);
        name.value = '';
        indexParts = [];
        invalidate();
    };
    discard.onclick = () => {
        active.changes = [];
        invalidate();
    };

    async function submit(isApply) {
        const batch = active;
        if (!batch || batch.pending || (isApply ? apply.disabled : review.disabled)) return;
        const fields = {connection:batch.profile.id, table:batch.table,
            revision:batch.revision, changes:JSON.stringify(batch.changes)};
        if (isApply) fields.preview = batch.preview.token;
        else batch.preview = undefined;
        batch.pending = true;
        message(isApply ? 'Applying schema changes…' : 'Preparing SQL preview…');
        paint();
        try {
            const result = await request(isApply ? 'schemaApply' : 'schemaPreview', fields);
            if (isApply) {
                batches.get(batch.profile).delete(batch.table);
                stagedBatches.delete(batch);
                batch.changes = [];
                batch.preview = undefined;
                applied(batch.profile, batch.table);
            } else batch.preview = result;
            if (active === batch) message(isApply ? 'Schema changes applied.' : '');
        } catch (error) {
            if (isApply) batch.preview = undefined;
            if (active === batch) message(error.message, true);
        } finally {
            batch.pending = false;
            if (active === batch) {
                paint();
                if (!isApply && batch.preview) byId('dbSchemaSql').focus();
            }
        }
    }
    review.onclick = () => submit(false);
    apply.onclick = () => submit(true);

    return {
        hasDraft:() => stagedBatches.size > 0 || !!(active && (name.value || indexParts.length)),
        show(profile, table, data) {
            if (!data.revision) {
                active = undefined;
                panel.hidden = true;
                return;
            }
            if (!batches.has(profile)) batches.set(profile, new Map());
            const tables = batches.get(profile);
            if (!tables.has(table)) tables.set(table, {profile, table, revision:data.revision, changes:[]});
            const batch = tables.get(table);
            if (active !== batch) {
                form.reset();
                indexParts = [];
                panel.open = !!batch.changes.length;
                message('');
            }
            active = batch;
            batch.data = data;
            if (!batch.changes.length) batch.revision = data.revision;
            panel.hidden = false;
            paint();
        },
        hide() {
            active = undefined;
            panel.hidden = true;
        }
    };
}
