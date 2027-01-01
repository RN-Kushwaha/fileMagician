import { node, line, field, action, hint } from './workbench-controls.js';

function tools(row) {
    const box = node(row,'div');
    box.style.gridColumn = '1 / -1';
    return box;
}

// Preserve duplicate keys and exact numeric tokens. Parsing is for validation only.
function pretty(value) {
    JSON.parse(value);
    let depth = 0;
    const indent = ()=>'\n'+'  '.repeat(Math.min(depth,32));
    return value.replace(/"(?:\\.|[^"\\])*"|\s+|[{}[\],:]/g,token=>{
        if (token.startsWith('"')) return token;
        if ('[{'.includes(token)) { depth++; return token+indent(); }
        if (']}'.includes(token)) { depth--; return indent()+token; }
        if (token===',') return ','+indent();
        return token===':'?': ':'';
    });
}

// Draw coordinates locally. No map service, feature properties or external URLs are used.
export function showGeometry(parent,text) {
    if (text.length>65536) throw new Error('Preview up to 64 KiB of GeoJSON.');
    const value = JSON.parse(text);
    const paths = [], points = [];
    function path(coords,closed=false) {
        if (!Array.isArray(coords) || !coords.length || paths.length>=512) throw new Error('Choose up to 512 nonempty paths.');
        for (const p of coords) {
            if (!Array.isArray(p) || !Number.isFinite(p[0]) || !Number.isFinite(p[1]) ||
                Math.abs(p[0])>180 || Math.abs(p[1])>90 || points.length>=4096) throw new Error('Use up to 4,096 longitude and latitude pairs.');
            points.push(p);
        }
        paths.push({coords,closed});
    }
    function visit(g,depth=0) {
        if (!g || depth>6) throw new Error('Unsupported GeoJSON nesting.');
        const c = g.coordinates;
        switch (g.type) {
            case 'Feature': return visit(g.geometry,depth+1);
            case 'FeatureCollection': return g.features.forEach(item=>visit(item,depth+1));
            case 'GeometryCollection': return g.geometries.forEach(item=>visit(item,depth+1));
            case 'Point': return path([c]);
            case 'MultiPoint': return c.forEach(p=>path([p]));
            case 'LineString': return path(c);
            case 'MultiLineString': return c.forEach(line=>path(line));
            case 'Polygon': return c.forEach(ring=>path(ring,true));
            case 'MultiPolygon': return c.forEach(p=>p.forEach(ring=>path(ring,true)));
            default: throw new Error('Choose a GeoJSON geometry, feature or collection.');
        }
    }
    visit(value);
    if (!points.length) throw new Error('No coordinates to preview.');
    const x = points.map(p=>p[0]), y = points.map(p=>p[1]);
    const west = Math.min(...x), east = Math.max(...x), south = Math.min(...y), north = Math.max(...y);
    const scale = Math.min(448/Math.max(1e-9,east-west),208/Math.max(1e-9,north-south));
    const canvas = node(parent,'canvas');
    canvas.width = 480;
    canvas.height = 240;
    canvas.style.maxWidth = '100%';
    const caption = value.type+' · '+points.length+' points · Longitude '+west+' to '+east+' · Latitude '+south+' to '+north;
    canvas.setAttribute('role','img');
    canvas.setAttribute('aria-label',caption);
    const ctx = canvas.getContext('2d');
    ctx.strokeStyle = ctx.fillStyle = getComputedStyle(parent).color;
    ctx.lineWidth = 2;
    for (const {coords,closed} of paths) {
        ctx.beginPath();
        for (const [lng,lat] of coords) {
            const a = 240+(lng-(west+east)/2)*scale, b = 120-(lat-(south+north)/2)*scale;
            if (coords.length===1) ctx.arc(a,b,4,0,2*Math.PI);
            else ctx.lineTo(a,b);
        }
        if (closed) ctx.closePath();
        ctx.stroke();
    }
    hint(parent,caption);
}

export function textEditor(row,input,column) {
    if (input.rows<3 && !/json|clob/.test(column.type)) return;
    const box = tools(row);
    const buttons = line(box);
    const status = hint(box,'');
    const expand = action(buttons,'Expand editor',()=>{
        input.rows = input.rows===14?3:14;
        expand.textContent = input.rows===14?'Collapse editor':'Expand editor';
        input.focus();
    });
    action(buttons,'Check JSON',()=>{
        try { JSON.parse(input.value); status.textContent='Valid JSON'; }
        catch (error) { status.textContent = error.message; }
    });
    action(buttons,'Format JSON',()=>{
        try {
            const formatted = pretty(input.value);
            if (new TextEncoder().encode(formatted).length>65536) throw new Error('Formatted value exceeds 64 KiB.');
            input.value = formatted;
            input.dispatchEvent(new Event('input',{bubbles:true}));
            input.rows = 14;
            expand.textContent = 'Collapse editor';
        } catch (error) { status.textContent = error.message; }
    });
    const preview = node(box,'div');
    action(buttons,'Preview GeoJSON',()=>{
        preview.replaceChildren();
        status.textContent = '';
        try { showGeometry(preview,input.value); }
        catch (error) { status.textContent = error.message; }
    });
    input.addEventListener('input',()=>{ preview.replaceChildren(); status.textContent = new TextEncoder().encode(input.value).length+' / 65,536 bytes'; });
}

export function binaryEditor(row,mode,column,session,request) {
    const box = tools(row);
    const buttons = line(box);
    const status = hint(box,'');
    let encoded;
    if (column.bytes!=null && session.id!==undefined) {
        const download = action(buttons,'Download · '+Number(column.bytes).toLocaleString()+' bytes',async()=>{
            download.disabled = true;
            try {
                let offset = 0;
                const chunks = [];
                do {
                    const part = await request('rowBlob',{...session.target,column:column.name,offset},session.controller.signal);
                    const bytes = Uint8Array.from(atob(part.chunk),char=>char.charCodeAt(0));
                    if (part.length!==Number(column.bytes) || (!bytes.length && part.length)) throw new Error('Download interrupted. Reopen the row.');
                    chunks.push(bytes);
                    offset += bytes.length;
                    status.textContent = offset.toLocaleString()+' bytes read';
                } while (offset<Number(column.bytes));
                const link = document.createElement('a');
                link.href = URL.createObjectURL(new Blob(chunks,{type:'application/octet-stream'}));
                link.download = 'field.bin';
                link.click();
                setTimeout(()=>URL.revokeObjectURL(link.href),1000);
            } catch (error) { status.textContent = error.message; }
            finally { download.disabled = false; }
        });
    }
    if (/^(?:binary|varbinary|(?:tiny|medium|long)?blob|bytea)$/.test(column.type)) {
        const file = field(buttons,'Choose replacement · 16 MiB max','file');
        file.style.maxWidth = '100%';
        const option = new Option('Use selected file','binary');
        mode.add(option);
        mode.disabled = false;
        file.onchange = async()=>{
            const value = file.files[0];
            encoded = undefined;
            if (!value || value.size>16777216) {
                status.textContent = 'Select a file up to 16 MiB.';
                return;
            }
            try {
                if (value.size>524288) {
                    encoded = value;
                    mode.value = 'binary';
                    status.textContent = 'Saving uploads '+value.name+' in chunks · '+value.size.toLocaleString()+' bytes';
                    return;
                }
                const bytes = new Uint8Array(await value.arrayBuffer());
                if (value!==file.files[0]) return;
                let text = '';
                for (let i=0;i<bytes.length;i+=8192) text += String.fromCharCode(...bytes.subarray(i,i+8192));
                encoded = btoa(text);
                mode.value = 'binary';
                status.textContent = 'Saving replaces this field with '+value.name+' · '+value.size+' bytes';
            } catch (error) { status.textContent = error.message; }
        };
    }
    return ()=>encoded;
}

export async function references(session,request,inputs) {
    const {signal} = session.controller;
    const {connection,table} = session.target;
    const source = await request('structure',{connection,table},signal);
    for (const key of source.foreignKeys) {
        if (signal.aborted || key.schema!==source.schema || !key.columns.length) continue;
        const controls = key.columns.map(([local])=>inputs.find(item=>item.name===local));
        if (controls.some(item=>!item?.input)) continue;
        const control = controls[0];
        const target = key.columns[0][1];
        const box = tools(control.row);
        const buttons = line(box);
        const search = field(buttons,'Find in '+key.table,'search');
        const results = node(box,'div');
        const find = action(buttons,'Look up key',async()=>{
            find.disabled = true;
            results.replaceChildren();
            try {
                const info = await request('structure',{connection,table:key.table},signal);
                const text = info.columns.filter(c=>/char|text/i.test(c.label)).slice(0,4);
                const label = text[0]?.name;
                const filters = !search.value?[]:[{column:label || target,operator:label?'contains':'equals',value:search.value}];
                const data = await request('rows',{connection,table:key.table,filters:JSON.stringify(filters)},signal);
                const indexes = key.columns.map(([,name])=>data.columns.findIndex(c=>c.name===name));
                if (!data.rows.length) hint(results,'No matching rows.');
                if (label) hint(results,'Search by '+label+' · Up to 25 matches');
                for (const row of data.rows) {
                    const values = indexes.map(i=>row[i]);
                    if (values.some((value,i)=>value==null || String(value).length>=256 || !data.columns[indexes[i]].sortable)) continue;
                    const caption = label?row[data.columns.findIndex(c=>c.name===label)]:'';
                    action(results,values.join(' / ')+(caption?' · '+caption:''),()=>{
                        controls.forEach(({input},i)=>{
                            input.value = values[i];
                            input.dispatchEvent(new Event('input',{bubbles:true}));
                        });
                        results.replaceChildren();
                    });
                }
            } catch (error) { hint(results,error.message); }
            finally { find.disabled = false; }
        });
    }
}
