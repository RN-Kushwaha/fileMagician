import { senderOptions } from './senderOptions.js';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';
import { templateStarters } from './templateStarters.js';

const types = {
    header:'Heading',logo:'Logo',text:'Text',image:'Image',button:'Button',columns:'Two columns',
    divider:'Divider',social:'Social link',footer:'Footer',html:'HTML',
};
const links = new Set(['logo','image','button','social','footer']);
const safePreview = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'">';

function element(tag,text) {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
}

function download(name,text,type) {
    const link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([text],{type}));
    link.download = name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href),30000);
}

export function mountEmailDesigner() {
    const panel = byId('emailDesigner');
    const model = byId('emailTemplateModel');
    const test = byId('emailTemplateTest');
    const names = byId('emailTemplateList');
    const starters = byId('emailTemplateStarter');
    const versions = byId('emailTemplateVersions');
    const versionButton = byId('emailRestoreVersion');
    const blocks = byId('emailBlocks');
    const reuse = byId('emailReuseTemplate');
    const section = byId('emailReuseSection');
    const color = byId('emailCopyBrand');
    const append = byId('emailCopySection');
    const samples = byId('emailSample');
    const type = byId('emailBlockType');
    const status = byId('emailDesignerStatus');
    const frame = byId('emailPreviewFrame');
    const code = byId('emailPreviewCode');
    let folder, site, draft, saved, result, focus, dragged;
    let busy = false, dirty = false, timer, previewRevision = 0;

    starters.replaceChildren(...templateStarters.map(({name},index) => new Option(name,index)));
    type.replaceChildren(...Object.entries(types).map(([key,label]) => new Option(label,key)));
    type.value = 'text';
    const url = params => routeUrl('formInbox',{view:'templates',folder,...params});
    const details = () => ({template:JSON.stringify(draft),sample:samples.value,siteName:byId('emailSampleSite').value,siteLogo:byId('emailSampleLogo').value});

    function previews() {
        const view = byId('emailPreviewKind').value;
        frame.hidden = view !== 'desktop' && view !== 'mobile';
        frame.toggleAttribute('data-mobile',view === 'mobile');
        code.hidden = !frame.hidden;
        if (result) {
            if (frame.hidden) code.textContent = view === 'source' ? result.html : result.text;
            else frame.srcdoc = safePreview + result.html.replace(/<a href="[^"]*"/g,'<a');
        }
    }

    async function preview() {
        if (!draft || !site?.writable) return;
        const revision = ++previewRevision;
        try {
            const response = await request(url(),{action:'preview',...details()});
            if (revision !== previewRevision) return;
            result = response;
            byId('emailPreviewSubject').textContent = result.subject;
            byId('emailPreviewWarnings').replaceChildren(...result.warnings.map(warning => element('li',warning)));
            byId('emailPlaceholderOptions').replaceChildren(...result.fields.map(field => new Option(field,field)));
            previews();
        } catch (error) {
            if (revision === previewRevision) status.textContent = error.message;
        }
    }

    function schedule(changed = true) {
        if (changed) dirty = true;
        ++previewRevision;
        clearTimeout(timer);
        timer = setTimeout(preview,200);
    }

    function move(from,to) {
        if (from === to || from < 0 || to < 0 || to >= draft.blocks.length) return;
        const [block] = draft.blocks.splice(from,1);
        draft.blocks.splice(to,0,block);
        renderBlocks();
        blocks.children[to]?.querySelector('button').focus();
        schedule();
    }

    function renderBlocks() {
        blocks.replaceChildren();
        const writable = site?.writable;
        draft.blocks.forEach((block,index) => {
            const item = document.createElement('li');
            const card = document.createElement('fieldset');
            card.disabled = !writable;
            card.append(element('legend',types[block.type]));
            const actions = document.createElement('div');
            actions.className = 'compactToolbar';
            for (const [label,handler,disabled] of [
                ['Move up',() => move(index,index - 1),index === 0],
                ['Move down',() => move(index,index + 1),index === draft.blocks.length - 1],
                ['Remove',() => { draft.blocks.splice(index,1); renderBlocks(); schedule(); },false],
            ]) {
                const button = element('button',label);
                button.type = 'button';
                button.disabled = disabled;
                button.onclick = handler;
                actions.append(button);
            }
            card.append(actions);
            if (writable) {
                card.querySelector('legend').draggable = true;
                card.ondragstart = event => { dragged = index; event.dataTransfer.setData('text/plain',String(index)); };
                card.ondragover = event => { if (Number.isInteger(dragged)) event.preventDefault(); };
                card.ondragend = () => { dragged = undefined; };
                card.ondrop = event => {
                    if (!Number.isInteger(dragged)) return;
                    event.preventDefault();
                    move(dragged,index);
                    dragged = undefined;
                };
            }
            const addField = (key,label,multiline = false) => {
                const wrapper = element('label',label);
                const input = document.createElement(multiline ? 'textarea' : 'input');
                input.value = block[key] ?? '';
                input.maxLength = multiline ? 2400 : 1200;
                if (key === 'text') input.maxLength = 4800;
                if (multiline) input.rows = 2;
                input.onfocus = () => { focus = input; };
                input.oninput = () => { block[key] = input.value; schedule(); };
                wrapper.append(input);
                card.append(wrapper);
                return input;
            };
            if (block.type !== 'divider') addField('text',block.type === 'html' ? 'HTML markup' :
                ['image','logo'].includes(block.type) ? 'Alt text' : 'Content',true);
            if (block.type === 'columns') addField('second','Second column',true);
            if (block.type === 'footer') addField('second','Link label');
            if (links.has(block.type)) {
                const input = addField('url','URL or dynamic field');
                const check = element('button','Check URL');
                const output = element('output','');
                check.type = 'button';
                const update = () => {
                    output.textContent = '';
                    check.disabled = !/^https:\/\/[^?#{}\s]+$/.test(input.value);
                };
                input.addEventListener('input',update);
                update();
                check.onclick = async () => {
                    const target = input.value;
                    if (!confirm('Send an HTTPS HEAD request from this server to check this public URL?\n' + target)) return;
                    check.disabled = true;
                    output.textContent = 'Checking URL…';
                    try {
                        const response = await request(url(),{action:'checkLink',template:JSON.stringify(draft),index,confirm:'1'});
                        if (input.value === target) output.textContent = response.notice;
                    } catch (error) {
                        if (input.value === target) output.textContent = error.message;
                    } finally {
                        if (input.value === target) check.disabled = false;
                    }
                };
                card.append(check,output);
            }
            addField('when','Show when this field');
            addField('equals','Matches this value');
            item.append(card);
            blocks.append(item);
        });
    }

    function choose(template,record = null) {
        saved = record;
        draft = structuredClone(template);
        focus = null;
        dirty = false;
        names.value = saved?.id ?? '';
        for (const key of ['name','subject','preheader','accent','text']) model.elements.namedItem(key).value = draft[key];
        versions.replaceChildren(...Object.entries(saved?.versions || {}).reverse().map(([number,version]) =>
            new Option('Version ' + number + ' · ' + new Date(version.saved * 1000).toLocaleString(),number)));
        versionButton.disabled = !site?.writable || !saved || saved.version < 2;
        renderBlocks();
        schedule(false);
    }

    async function reload() {
        const selection = saved?.id ?? '';
        const path = folder;
        const list = await request(url({samples:'1'}));
        if (path !== folder) return;
        reuse.replaceChildren(new Option('Choose a template',''),...list.templates.map(item => new Option(item.name,item.id)));
        section.replaceChildren();
        append.disabled = color.disabled = true;
        names.replaceChildren(new Option('Unsaved template',''),...list.templates.map(item => new Option(item.name,item.id)));
        names.value = selection;
        samples.replaceChildren(new Option('Example submission',''),...list.samples.map(item => new Option(item.form + ' · ' + item.id,item.id)));
    }

    async function operate(work) {
        if (!site?.writable || busy) return;
        busy = true;
        try { await work(); }
        catch (error) { status.textContent = error.message; }
        finally { busy = false; }
    }

    reuse.onchange = async () => {
        const id = reuse.value;
        const path = folder;
        section.replaceChildren();
        append.disabled = color.disabled = true;
        if (!id) return;
        try {
            const {template} = await request(url({template:id}));
            if (path !== folder || reuse.value !== id) return;
            section.replaceChildren(new Option('All blocks',''),...template.blocks.map((block,i) =>
                new Option((i + 1) + ' · ' + types[block.type] + ' ' + block.text.slice(0,32),i)));
            color.disabled = false;
            append.disabled = !template.blocks.length;
            color.onclick = () => {
                draft.accent = model.elements.namedItem('accent').value = template.accent;
                schedule();
            };
            append.onclick = () => {
                const add = section.value === '' ? template.blocks : [template.blocks[Number(section.value)]];
                if (draft.blocks.length + add.length > 24) {
                    status.textContent = 'Templates can contain up to 24 blocks.';
                    return;
                }
                draft.blocks.push(...structuredClone(add));
                renderBlocks();
                schedule();
                status.textContent = 'Section added.';
            };
        } catch (error) { status.textContent = error.message; }
    };
    names.onchange = () => {
        const id = names.value;
        if (dirty && !confirm('Discard unsaved edits to this email template?')) {
            names.value = saved?.id ?? '';
            return;
        }
        void operate(async () => {
            const record = id ? await request(url({template:id})) : null;
            choose(record?.template ?? templateStarters[0],record);
        });
    };
    byId('emailTemplateNew').onclick = () => {
        if (!dirty || confirm('Discard unsaved edits to this email template?')) choose(templateStarters[Number(starters.value)]);
    };
    model.oninput = event => {
        const key = event.target.name;
        if (!['name','subject','preheader','accent','text'].includes(key)) return;
        draft[key] = event.target.value;
        schedule();
    };
    model.onfocusin = event => {
        if (['subject','preheader','text'].includes(event.target.name)) focus = event.target;
    };
    byId('emailGenerateText').onclick = () => operate(async () => {
        if (draft.text && !confirm('Replace the current plain text override?')) return;
        if (draft.blocks.some(block => block.when) && !confirm('A static text override omits conditional blocks. Continue?')) return;
        const current = previewRevision;
        const {text} = await request(url(),{action:'editableText',...details()});
        if (current !== previewRevision) return;
        const input = model.elements.namedItem('text');
        input.value = draft.text = text;
        input.focus();
        schedule();
    });
    byId('emailInsertField').onclick = () => {
        const target = focus?.isConnected ? focus : model.elements.namedItem('subject');
        const key = byId('emailPlaceholder').value.trim();
        if (!/^[a-z][a-z0-9_.-]*$/i.test(key)) return;
        target.setRangeText('{{' + key + '}}',target.selectionStart,target.selectionEnd,'end');
        target.dispatchEvent(new Event('input',{bubbles:true}));
        target.focus();
    };
    byId('emailAddBlock').onclick = () => {
        if (draft.blocks.length >= 24) return;
        draft.blocks.push({type:type.value,text:'',second:'',url:'',when:'',equals:''});
        renderBlocks();
        blocks.lastElementChild.querySelector('textarea,input')?.focus();
        schedule();
    };
    async function save(action,extra = {}) {
        const record = await request(url(),{action,id:saved?.id ?? '',version:saved?.version ?? 0,...details(),...extra});
        choose(record.template,record);
        await reload();
        status.textContent = 'Saved template version ' + record.version + '.';
    }
    model.onsubmit = event => { event.preventDefault(); void operate(() => save('save')); };
    versionButton.onclick = () => {
        if (!dirty || confirm('Replace the unsaved edits with this version?')) {
            void operate(() => save('restore',{restore:versions.value}));
        }
    };
    samples.onchange = () => schedule(false);
    byId('emailSampleLogo').oninput = () => schedule(false);
    byId('emailSampleSite').oninput = () => schedule(false);
    byId('emailPreviewKind').onchange = previews;
    byId('emailExportHtml').onclick = () => operate(async () => {
        const rendered = await request(url(),{action:'preview',...details()});
        download('email-template.html',rendered.html,'text/html;charset=utf-8');
    });
    byId('emailExportEml').onclick = () => operate(async () => {
        const {eml} = await request(url(),{action:'eml',...details(),to:test.elements.namedItem('to').value});
        download('email-template.eml',eml,'message/rfc822');
    });
    test.onsubmit = event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(test));
        test.elements.namedItem('confirmLive').checked = false;
        void operate(async () => {
            const sent = await request(url(),{action:'test',...details(),...data});
            status.textContent = sent.notice;
        });
    };

    panel.ontoggle = () => {
        if (panel.open && site?.writable) void operate(reload);
    };

    return (path,settings) => {
        const changed = folder !== path;
        folder = path;
        site = settings;
        panel.hidden = !settings.writable;
        if (!settings.writable) return;
        if (changed || !draft) choose(templateStarters[0]);
        senderOptions(test,settings);
        if (location.hash === '#emailDesigner') {
            panel.open = true;
            panel.scrollIntoView();
        }
        if (panel.open) void operate(reload);
    };
}
