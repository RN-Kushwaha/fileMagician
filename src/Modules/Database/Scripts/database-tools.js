import { byId, csrf, notify } from '../../../Shared/Scripts/api.js';
import { projectId, routeUrl } from '../../../Shared/Scripts/routes.js';
import { copyText } from '../../../Shared/Scripts/clipboard.js';
import { tableDesigner } from './table-designer.js';

const rowCount = value => value.toLocaleString()+(value===1?' row':' rows');

export function download(connection, transfer, part) {
    // Let the browser stream the attachment to disk without creating a large JS blob.
    const form = document.createElement('form');
    form.method = 'post';
    form.action = routeUrl('databaseApi');
    form.target = '_blank';
    form.rel = 'noopener';
    const args = {operation:'downloadData',connection,transfer,csrf};
    if (part) args.part = part;
    for (const [name,value] of Object.entries(args)) {
        const input = document.createElement('input');
        Object.assign(input,{type:'hidden',name,value});
        form.append(input);
    }
    document.body.append(form);
    form.submit();
    form.remove();
}

export function chunkData(blob) {
    return new Promise((resolve,reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result.split(',')[1]);
        reader.onerror = () => reject(new Error('Cannot read that file. Select the file again.'));
        reader.readAsDataURL(blob);
    });
}

export function downloadParts(parent,connection,data) {
    if (!['csv','jsonl'].includes(data.format) || data.bytes<=67108864) return;
    const box = document.createElement('details');
    const title = document.createElement('summary');
    title.textContent = 'Download in 64 MiB parts';
    const info = document.createElement('p');
    info.textContent = 'Retry individual parts here. Join them in number order as raw bytes before opening. Closing the review or downloading the whole file ends part access.';
    box.append(title,info);
    const controls = document.createElement('div');
    controls.className = 'toolbar';
    for (let i=1;i<=Math.ceil(data.bytes/67108864);i++) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'compactButton';
        button.textContent = 'Part '+i;
        button.onclick = ()=>download(connection,data.transfer,i);
        controls.append(button);
    }
    box.append(controls);
    parent.append(box);
}

async function verifyPrefix(request,transfer,file,progress,paused) {
    let start = 0;
    do {
        const {offset,length,hashes} = await request('uploadStatus',{transfer,start});
        if (file.size!==length) throw new Error('Select the same file or discard the paused upload.');
        if (offset && !crypto.subtle) throw new Error('Resume needs a secure connection to verify this file. Discard the upload to restart.');
        for (const expected of hashes) {
            if (paused()) return start;
            const end = Math.min(start+4194304,offset);
            const bytes = await file.slice(start,end).arrayBuffer();
            const hash = new Uint8Array(await crypto.subtle.digest('SHA-256',bytes));
            if (Array.from(hash,b=>b.toString(16).padStart(2,'0')).join('')!==expected) throw new Error('File contents differ. Select the original file or discard the upload.');
            progress.value = start = end;
        }
        if (start===offset) return start;
    } while (!paused());
    return start;
}

function transfers(profile, active, readonly, changed, request) {
    const mode = byId('dbTransferMode');
    const table = byId('dbTransferTable');
    const format = byId('dbTransferFormat');
    const file = byId('dbTransferFile');
    const nulls = byId('dbNulls');
    const separator = byId('dbSeparator');
    const list = byId('dbBackupList');
    const filter = byId('dbBackupFilter');
    const choices = () => [...list.querySelectorAll('input:checked')].map(input=>input.value);
    const count = () => { byId('dbBackupCount').textContent = choices().length+' of 128 selected'; };
    const uploading = () => ['import','restore','fresh','snapshot'].includes(mode.value);
    const backup = () => ['backup','restore','fresh','native','snapshot'].includes(mode.value);
    const csv = () => !backup() && format.value==='csv';
    const mappings = byId('dbMappings');
    const duplicates = byId('dbDuplicates');
    byId('dbPrecise').checked = false;
    duplicates.value = 'reject';
    byId('dbEncoding').value = 'UTF-8';
    byId('dbNullMarker').value = '\\N';
    byId('dbMapColumn').onclick = () => {
        const row = document.createElement('div');
        row.className = 'dbRule';
        for (const name of ['File heading','Destination column']) {
            const label = document.createElement('label');
            label.textContent = name;
            const input = document.createElement('input');
            input.maxLength = 128;
            label.append(input);
            row.append(label);
        }
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'compactButton';
        remove.textContent = 'Remove';
        remove.onclick = ()=>{ row.remove(); changed(); };
        row.append(remove);
        mappings.append(row);
        row.querySelector('input').focus();
        changed();
    };
    mode.value = profile.tables.length?'export':'fresh';
    byId('dbExportColumn').value = byId('dbExportValue').value = '';
    mode.options[6].hidden = readonly || profile.driver!=='sqlite';
    byId('dbSnapshotPath').value = '';
    mode.options[4].hidden = readonly;
    mode.options[2].hidden = mode.options[3].hidden = readonly;
    table.replaceChildren(...profile.tables.map(name=>new Option(name,name)));
    if (profile.tables.includes(active)) table.value = active;
    file.value = filter.value = '';
    format.value = 'csv';
    separator.value = ',';
    nulls.checked = false;
    list.replaceChildren();
    for (const name of profile.tables) {
        const label = document.createElement('label');
        const input = document.createElement('input');
        Object.assign(input,{type:'checkbox',value:name,checked:name===table.value});
        label.append(input,' '+name);
        list.append(label);
    }
    filter.oninput = () => {
        for (const label of list.children) label.hidden = !label.textContent.toLowerCase().includes(filter.value.toLowerCase());
    };
    list.oninput = count;
    byId('dbBackupAll').onclick = () => {
        for (const label of list.children) if (!label.hidden) label.firstChild.checked = true;
        count();
        changed();
    };
    byId('dbBackupNone').onclick = () => {
        for (const input of list.querySelectorAll('input')) input.checked = false;
        count();
        changed();
    };
    function update() {
        file.value = '';
        mappings.replaceChildren();
        byId('dbExportFilter').hidden = mode.value!=='export';
        byId('dbImportOptions').hidden = mode.value!=='import';
        byId('dbMapColumn').hidden = byId('dbNullMarker').parentElement.hidden = byId('dbEncoding').parentElement.hidden = !csv();
        table.parentElement.hidden = format.parentElement.hidden = backup();
        separator.parentElement.hidden = !csv();
        nulls.parentElement.hidden = !csv() || !uploading();
        file.parentElement.hidden = !uploading();
        byId('dbSnapshot').hidden = mode.value!=='snapshot';
        file.accept = mode.value==='snapshot'?'.sqlite,.sqlite3,.db,.db3':backup()?'.fmbackup':csv()?'.csv,.tsv,.txt':'.jsonl,.ndjson';
        const info = byId('dbBackupInfo');
        info.hidden = !['native','backup'].includes(mode.value);
        if (!info.hidden) {
            const status = document.createElement('p');
            info.replaceChildren(status);
            status.textContent = 'Checking backup support…';
            request('backupInfo').then(({tool,coverage,warnings})=>{
                status.textContent = (tool || 'Native export unavailable')+' · Visible objects · '+
                    coverage.map(row=>[row.kind,row.engine || row.owner,row.total].filter(Boolean).join(' ')).join(' · ')+' '+warnings.join(' ');
            }).catch(error=>{ status.textContent = 'Coverage unavailable · '+error.message; });
        }
        byId('dbBackupTables').hidden = mode.value!=='backup';
        const help = mode.selectedOptions[0].dataset;
        byId('dbTransferHelp').textContent = (csv() && help.csv) || (profile.driver==='sqlite' && help.sqlite) || help.help;
        count();
        changed();
    }
    mode.onchange = format.onchange = update;
    return {
        start:update, uploading, file,
        review:()=>uploading()?'Review file':backup()?'Prepare backup':'Prepare export',
        action:()=>!uploading()?'Download':mode.value==='snapshot'?'Create verified copy':mode.value==='fresh'?'Create and verify':backup()?'Restore rows':'Append rows',
        args() {
            const args = {precise:byId('dbPrecise').checked?'1':'0',format:backup()?'fmbackup':format.value};
            if (mode.value==='snapshot') return {format:'sqlite',destination:byId('dbSnapshotPath').value.trim()};
            if (mode.value==='native') return {format:'native'};
            if (mode.value==='export' && byId('dbExportColumn').value) {
                args.filters = JSON.stringify([{column:byId('dbExportColumn').value,operator:byId('dbExportOperator').value,value:byId('dbExportValue').value}]);
            }
            if (mode.value==='fresh') args.fresh = '1';
            if (mode.value==='import') {
                args.duplicates = duplicates.value;
                if (csv()) {
                    args.nullMarker = byId('dbNullMarker').value;
                    args.encoding = byId('dbEncoding').value;
                    const pairs = [...mappings.children].map(row=>[...row.querySelectorAll('input')].map(input=>input.value));
                    if (pairs.flat().some(v=>!v) || new Set(pairs.map(([v])=>v)).size!==pairs.length) throw new Error('Fill in each mapping with a distinct source heading.');
                    args.mapping = JSON.stringify(Object.fromEntries(pairs));
                }
            }
            if (csv()) Object.assign(args,{separator:separator.value==='tab'?'\t':separator.value,nulls:nulls.checked?'1':'0'});
            if (uploading()) {
                if (!backup()) args.table = table.value;
            } else args.tables = JSON.stringify(backup()?choices():[table.value]);
            return args;
        }
    };
}

export function startDatabaseTools(query, readonly, connection, selected, hasDrafts, refresh) {
    const dialog = byId('dbTools');
    const status = byId('dbToolsStatus');
    const fields = byId('dbToolsFields');
    const result = byId('dbToolReview');
    const summary = byId('dbToolSummary');
    const preview = byId('dbToolPreview');
    const review = byId('dbToolReviewButton');
    const apply = byId('dbToolApply');
    const close = dialog.querySelector('[data-dismiss]');
    const stop = byId('dbStopUpload');
    const progress = byId('dbUploadProgress');
    const copy = byId('dbCopyDefinition');
    byId('dbCreate').hidden = readonly;
    byId('dbCreate').onclick = () => open(true);
    byId('dbTransfer').onclick = () => open(false);
    copy.onclick = () => copyText(preview.textContent,'SQL copied.');
    close.onclick = () => dialog.close();
    dialog.oncancel = event => { if (close.disabled) event.preventDefault(); };

    return (profile,mode)=>open(false,profile,mode);

    async function open(design,profile=connection(),mode) {
        const request = (operation,args={},signal) => query(operation,{connection:profile.id,...args},signal);
        let transfer, reviewed, tool, pausedId;
        const resume = byId('dbResumeUpload');
        const key = 'fm-upload:'+routeUrl('databaseApi')+':'+projectId+':'+profile.id;
        if (!design && !readonly) {
            try { pausedId = sessionStorage.getItem(key); } catch { /* Session storage is optional. */ }
        }
        function checkpoint(id) {
            pausedId = id;
            try {
                if (id) sessionStorage.setItem(key,id);
                else sessionStorage.removeItem(key);
            } catch { /* Resume in this dialog only. */ }
            resume.hidden = !id || design || !tool.uploading();
        }
        byId('dbDiscardUpload').onclick = ()=>{
            if (pausedId) request('cancelTransfer',{transfer:pausedId}).catch(()=>{ /* Expires after inactivity. */ });
            checkpoint(null);
            changed();
        };
        function message(text,error=false) {
            status.textContent = text;
            status.classList.toggle('databaseError',error);
        }
        function busy(value) {
            review.disabled = apply.disabled = fields.inert = resume.inert = close.disabled = value;
            dialog.setAttribute('aria-busy',String(value));
        }
        function clear() {
            if (transfer) request('cancelTransfer',{transfer}).catch(()=>{ /* The private file expires automatically. */ });
            transfer = reviewed = undefined;
            apply.hidden = result.hidden = true;
            review.hidden = false;
            preview.textContent = '';
            copy.hidden = !design;
            summary.replaceChildren();
            message('');
        }
        function changed() {
            clear();
            resume.hidden = !pausedId || design || !tool.uploading();
            review.textContent = design?'Review SQL':resume.hidden?tool.review():'Resume upload';
        }
        tool = design ? tableDesigner(profile,selected(),request,changed,message) : transfers(profile,selected(),readonly,changed,request);
        if (mode) byId('dbTransferMode').value = mode;
        byId('dbToolsTitle').textContent = design?'Table designer':'Data transfers';
        byId('dbToolsSource').textContent = [profile.name,profile.schema,profile.namespace].filter(Boolean).join(' · ');
        byId('dbTableDesign').hidden = !design;
        byId('dbDataTransfer').hidden = design;
        copy.hidden = !design;
        fields.oninput = event => { if (event.target.id!=='dbBackupFilter') changed(); };
        dialog.onclose = () => { clear(); byId('dbTransferFile').value = ''; };
        dialog.showModal();
        changed();
        busy(true);
        message('Loading options…');
        try {
            await tool.start();
            busy(false);
            (design?byId('dbDefinitionName'):byId('dbTransferMode')).focus();
        } catch (error) {
            busy(false);
            fields.inert = review.disabled = true;
            message(error.message,true);
            return;
        }
        function checkDrafts() {
            if (hasDrafts(profile.id)) throw new Error('Save or discard staged edits on this connection first.');
        }
        async function upload(args) {
            const file = tool.file.files[0];
            const data = ['csv','jsonl'].includes(args.format);
            if (!file || !file.size || file.size>(data?4294967296:536870912)) throw new Error('Select a nonempty file within the size limit.');
            let cancelled = false;
            stop.onclick = () => { cancelled = true; message('Pausing…'); };
            stop.hidden = progress.hidden = false;
            progress.max = file.size;
            progress.value = 0;
            message('Starting upload…');
            let offset = 0;
            if (pausedId) {
                message('Verifying uploaded bytes…');
                offset = await verifyPrefix(request,pausedId,file,progress,()=>cancelled);
            } else checkpoint((await request('startUpload',{size:file.size,format:args.format})).transfer);
            while (offset<file.size && !cancelled) {
                const chunk = await chunkData(file.slice(offset,offset+524288));
                offset = (await request('uploadChunk',{transfer:pausedId,offset,chunk})).offset;
                progress.value = offset;
                message('Uploading · '+Math.round(offset/file.size*100)+'%');
            }
            if (cancelled) return;
            stop.hidden = progress.hidden = true;
            message('Verifying file and destination…');
            const result = await request('reviewData',{...args,transfer:pausedId});
            transfer = pausedId;
            checkpoint(null);
            return result;
        }
        review.onclick = async () => {
            clear();
            busy(true);
            try {
                const args = tool.args();
                const writing = design || tool.uploading();
                if (writing) checkDrafts();
                message(design?'Checking table definition…':'Preparing data…');
                const data = design ? await request('designPreview',args)
                    : writing ? await upload(args) : await request('exportData',args);
                if (!data) { changed(); message('Upload paused.'); return; }
                if (data.transfer) transfer = data.transfer;
                reviewed = {...args,preview:data.token};
                preview.hidden = !design;
                if (design) {
                    preview.textContent = data.sql;
                    message('Check the SQL before applying.');
                } else {
                    const stats = document.createElement('dl');
                    for (const {table,rows,columns} of data.summary) {
                        const title = document.createElement('dt');
                        title.textContent = rowCount(rows);
                        const detail = document.createElement('dd');
                        detail.textContent = table+(columns?' · '+columns.join(', '):'');
                        stats.append(title,detail);
                    }
                    if (data.sql) {
                        preview.hidden = copy.hidden = false;
                        preview.textContent = data.sql;
                    }
                    if (data.detail) summary.append(data.detail+' · ');
                    if (data.native) summary.append('Native backup · SHA-256 '+data.sha256);
                    if (data.warnings?.length) summary.append('Native recovery needed for '+data.warnings.join(' · '));
                    if (data.skipped) summary.append(data.skipped+' existing keys will be skipped.');
                    summary.append(stats);
                    if (!writing) downloadParts(summary,profile.id,data);
                    if (data.samples?.length) {
                        const labels = data.summary[0].columns.slice(0,10);
                        const grid = document.createElement('div');
                        grid.className = 'dbGrid';
                        grid.tabIndex = 0;
                        const table = document.createElement('table');
                        const head = table.createTHead().insertRow();
                        for (const name of labels) {
                            const column = document.createElement('th');
                            column.scope = 'col';
                            column.textContent = name;
                            head.append(column);
                        }
                        const body = table.createTBody();
                        for (const values of data.samples) {
                            const row = body.insertRow();
                            for (const value of values) {
                                const cell = row.insertCell();
                                cell.textContent = value ?? 'NULL';
                                if (value===null) cell.className = 'databaseNull';
                            }
                        }
                        grid.append(table);
                        summary.append('Sample · '+data.summary[0].table+' · up to 5 rows and 10 columns',grid);
                    }
                    message((data.native?'Snapshot · ':rowCount(data.count)+' · ')+(writing?'Reviewed, no changes yet':Math.ceil(data.bytes/1024).toLocaleString()+' KiB ready'));
                }
                apply.textContent = tool.action();
                apply.hidden = result.hidden = false;
                review.hidden = true;
                result.scrollIntoView({block:'nearest'});
            } catch (error) { changed(); message(error.message,true); }
            finally { stop.hidden = progress.hidden = true; busy(false); }
        };
        apply.onclick = async () => {
            if (!reviewed) return;
            if (!design && !tool.uploading()) {
                download(profile.id,transfer);
                transfer = undefined;
                clear();
                message('Download requested.');
                return;
            }
            busy(true);
            message(design?'Applying schema…':reviewed.format==='sqlite'?'Verifying snapshot…':'Writing rows in one transaction…');
            try {
                checkDrafts();
                const data = await request(design?'designApply':'applyData',design?reviewed:{...reviewed,transfer});
                transfer = undefined;
                dialog.close();
                if (data.id && data.native) return notify('Verified copy created at '+data.id+'. Add it as a new connection.');
                notify(design?'Schema changes applied.':rowCount(data.count)+(data.verification?' restored. Verified '+data.verification+'.':data.verified?' restored and verified.':' imported.')+(data.skipped?' '+data.skipped+' skipped.':''));
                await refresh(profile,data);
            } catch (error) { changed(); message(error.message,true); }
            finally { busy(false); }
        };
    }
}
