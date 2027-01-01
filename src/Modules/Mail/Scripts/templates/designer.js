import { decide } from '../../../../Shared/Scripts/panels.js';
import { mountSourceResize } from '../../../../Shared/Scripts/sourceResize.js';
import { mailDetail } from '../navigation.js';
import { iconButton } from '../../../../Shared/Scripts/iconButton.js';
import { ArrowUp, ArrowDown, ArrowUpToLine, ArrowDownToLine, GripVertical, Trash2, Heading, Image, Type, MousePointerClick,
    Columns2, SquareDashed, Minus, Link, PanelBottom, Code, Stamp, Link2 } from 'lucide';
import { blockMenu, enableBlockDrag, menuOption } from './blockControls.js';
import { formatting, inlineField, populate, supportsRich } from './inline.js';
import { designCanvas } from './designCanvas.js';
import { mountVersions } from './versions.js';
import { templateSource } from './source.js';
import { senderOptions } from './senderOptions.js';
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { mailTemplateFromUrl, routeUrl } from '../../../../Shared/Scripts/routes.js';
import { loadPreview, mountLibrary, previewDocument } from './library.js';

const types = {
    header:'Heading',logo:'Logo',text:'Text',image:'Image',button:'Button',columns:'Two columns',
    highlight:'Highlight',divider:'Divider',social:'Social link',footer:'Footer',html:'HTML',
};
const blockIcons = {
    header:Heading, logo:Stamp, text:Type, image:Image, button:MousePointerClick, columns:Columns2,
    highlight:SquareDashed, divider:Minus, social:Link, footer:PanelBottom, html:Code,
};
const links = new Set(['logo','image','button','social','footer']);
const properties = ['name','subject','preheader','accent','text','layout'];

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

export function mountEmailDesigner(onSaved) {
    const model = byId('emailTemplateModel');
    const test = byId('emailTemplateTest');
    const inspector = byId('emailInspector');
    const studio = byId('emailStudio');
    const library = byId('emailLibrary');
    const tools = byId('emailTools');
    const formats = byId('emailPreviewKind');
    const versions = mountVersions(() => ({saved,dirty}),
        template => request(url(),{action:'preview',...details(template)}),
        restore => operate(() => save('restore',{restore})));
    const blocks = byId('emailBlocks');
    const reuse = byId('emailReuseTemplate');
    const section = byId('emailReuseSection');
    const color = byId('emailCopyBrand');
    const append = byId('emailCopySection');
    const samples = byId('emailSample');
    const addBlock = byId('emailAddBlock');
    const picker = byId('emailBlockPicker');
    const moves = byId('emailBlockMoves');
    const bindMoveMenu = blockMenu(moves,inspector);
    const bindPicker = blockMenu(picker,inspector);
    const status = byId('emailDesignerStatus');
    const frame = byId('emailPreviewFrame');
    const code = byId('emailPreviewCode');
    let folder, site, draft, saved, result, focus;
    let busy = false, dirty = false, timer, previewRevision = 0;

    const design = byId('emailDesign');
    const html = byId('emailHtml');
    const canvas = byId('emailCanvas');
    const editor = byId('emailSource');
    const bar = byId('emailFormat');
    const rendered = byId('emailRendered');
    const modes = [...formats.children,design].filter(button => button !== html);
    const layout = byId('emailDesignerLayout');
    const divider = byId('emailSourceResize');
    const resizeSource = mountSourceResize(divider,inspector,layout,'--email-source-size',.5,[305,285]);
    const sourceActive = () => html.getAttribute('aria-pressed') === 'true';
    const previewKind = () => modes.find(button => button.getAttribute('aria-pressed') === 'true').value;
    const selected = () => [...blocks.children].findIndex(item => item.hasAttribute('data-selected'));
    const cardField = (index,key) => blocks.children[index]?.querySelector('[data-key=' + key + ']');
    const visual = designCanvas(canvas,bar,{
        draft:() => draft, selected,move,remove:removeBlock,changeType,
        activeField(field) { focus = field; },
        select(index) {
            if (byId('emailContent').hidden) tool('emailContent');
            selectBlock(index);
            const card = blocks.children[index];
            const bounds = inspector.getBoundingClientRect();
            const box = card.getBoundingClientRect();
            if (box.top < bounds.top || box.bottom > bounds.bottom) inspector.scrollTop += box.top - bounds.top - 12;
        },
        duplicate(index) {
            if (draft.blocks.length >= 24) return;
            draft.blocks.splice(index + 1,0,structuredClone(draft.blocks[index]));
            renderBlocks(index + 1);
            schedule();
        },
        update(index,key) {
            const field = cardField(index,key);
            if (field?.isContentEditable) populate(field,draft.blocks[index],key);
            else if (field) field.value = draft.blocks[index][key];
            schedule();
        },
    });
    const sourceEditor = templateSource(editor,(value,head) => {
        if (head !== null) {
            delete draft.customHtml;
            delete draft.fullDocument;
            draft.customHead = head;
        } else {
            draft.customHtml = value;
            draft.fullDocument = true;
        }
        customMode();
        schedule();
    });
    function customMode() {
        const overridden = draft.customHtml !== undefined;
        const content = tools.firstElementChild.getAttribute('aria-pressed') === 'true';
        const custom = overridden || sourceActive();
        const split = content && sourceActive();
        if (layout.hasAttribute('data-source') !== split) {
            editor.hidden = divider.hidden = !split;
            layout.toggleAttribute('data-source',split);
            inspector.scrollTop = 0;
            if (split) resizeSource();
        }
        rendered.hidden = !sourceActive();
        const state = byId('emailSourceState');
        state.hidden = !split;
        const hint = overridden
            ? 'Restore blocks to return to the original design.'
            : 'Edit inside <head> to keep using Design. Body edits switch to custom HTML.';
        if (state.textContent !== hint) state.textContent = hint;
        byId('emailResetSource').hidden = !overridden;
        byId('emailContent').hidden = !content || custom;
        inspector.firstElementChild.hidden = split;
        byId('emailMerge').hidden = !byId('emailTesting').hidden || (custom && content);
        design.disabled = overridden;
        for (const input of [hex,accent,model.elements.namedItem('layout')]) input.disabled = custom;
        byId('emailReuseTemplate').disabled = custom;
        if (custom) {
            reuse.value = '';
            append.disabled = color.disabled = true;
        }
    }
    function removeBlock(index) {
        draft.blocks.splice(index,1);
        const next = Math.min(index,draft.blocks.length - 1);
        renderBlocks(next);
        if (canvas.hidden) focusBlock(next);
        schedule();
    }
    function changeType(index,type) {
        const block = draft.blocks[index];
        if (!block || block.type === type) return;
        block.type = type;
        renderBlocks(index);
        if (canvas.hidden) focusBlock(index);
        schedule();
    }

    const name = model.elements.namedItem('name');
    const saveAs = byId('emailSaveAs');
    const canReplace = () => !dirty || decide('Discard unsaved edits to this email template?', 'Discard edits');
    let starter = 'new';
    const panels = new Map([['settings','emailSettings'],['testing','emailTesting']]);
    function address(base) {
        const query = new URL(base).searchParams;
        query.set('view','templates');
        query.set('template',saved?.id ?? starter);
        for (const key of ['panel','mode','preview']) query.delete(key);
        for (const [key,id] of panels) if (!byId(id).hidden) query.set('panel',key);
        const view = previewKind();
        if (sourceActive()) query.set('mode','source');
        else if (view === 'canvas') query.set('mode','design');
        else if (draft.customHtml !== undefined) query.set('mode','blocks');
        if (view !== 'desktop' && view !== 'canvas') query.set('preview',view);
        return new URL(routeUrl('mail',query),base).href;
    }
    function syncAddress() {
        if (studio.closest('[hidden]')) return;
        const next = address(location.href);
        if (location.href !== next) history.replaceState(history.state,'',next);
    }
    const {render:renderLibrary,designs} = mountLibrary(async key => {
        if (!await canReplace()) return;
        starter = key;
        choose(designs.get(key));
        if (key === 'new') {
            tool('emailSettings');
            name.focus();
            name.select();
        }
    },async id => {
        if (!await canReplace()) return;
        await operate(async () => {
            const record = await request(url({template:id}));
            choose(record.template,record);
        });
    },async (item,trigger) => {
        const message = 'Permanently delete “' + item.name + '” and all its saved versions?';
        if (!await decide(message,'Delete template',trigger)) return;
        await operate(async () => {
            await request(url(),{action:'delete',id:item.id,version:item.version});
            if (saved?.id === item.id) {
                saved = null;
                saveAs.hidden = true;
                if (dirty) schedule();
                else mailDetail(studio,null);
            }
            onSaved();
            await reload();
            status.textContent = 'Template deleted.';
        });
        byId('emailSearch').focus({preventScroll:true});
    });
    function tool(id) {
        picker.hidePopover();
        moves.hidePopover();
        for (const button of tools.children) {
            const panel = byId(button.getAttribute('aria-controls'));
            panel.hidden = panel.id !== id;
            button.setAttribute('aria-pressed',String(!panel.hidden));
        }
        customMode();
        byId('emailReuse').hidden = id !== 'emailSettings' || reuse.options.length < 2 || draft.customHtml !== undefined;
        focus = null;
        syncAddress();
    }
    for (const button of tools.children) button.onclick = () => {
        const panel = button.getAttribute('aria-controls');
        if (panel === 'emailContent' && draft.customHtml !== undefined && !sourceActive()) return toggleSource();
        tool(panel);
        previews();
    };
    const hex = byId('emailHex');
    const accent = byId('emailAccent');
    hex.oninvalid = () => tool('emailSettings');
    hex.oninput = () => {
        if (!hex.validity.valid) { dirty = true; versions.update('Invalid color'); return; }
        accent.value = draft.accent = hex.value.toLowerCase();
        schedule();
    };
    bindPicker(addBlock);
    for (const [type,label] of Object.entries(types)) {
        menuOption(picker,'Add ' + label,blockIcons[type],() => {
            if (!site?.writable || draft.blocks.length >= 24) return;
            draft.blocks.push({type,text:'',second:'',url:'',when:'',equals:''});
            renderBlocks(draft.blocks.length - 1);
            focusBlock(draft.blocks.length - 1);
            schedule();
        },label);
    }

    const url = params => routeUrl('formInbox',{view:'templates',folder,...params});
    const details = (template = draft) => ({template:JSON.stringify(template),sample:samples.value,siteName:byId('emailSampleSite').value,siteLogo:byId('emailSampleLogo').value});

    function envelope() {
        const reference = test.elements.namedItem('reference').value || site[site.environment];
        const sender = site.connections[reference];
        const recipient = test.elements.namedItem('to').value || 'alex@example.invalid';
        const displayName = sender?.sender || sender?.name || 'fileMagician';
        byId('emailFromName').textContent = displayName;
        byId('emailAvatar').textContent = Array.from(displayName)[0].toLocaleUpperCase();
        const address = byId('emailFromAddress');
        address.textContent = '<' + (sender?.from || 'hello@fileMagician.com') + '>';
        address.title = sender?.replyTo ? 'Reply-To ' + sender.replyTo : '';
        byId('emailTo').textContent = 'To ' + recipient;
    }
    test.addEventListener('input',envelope);

    function previews() {
        const view = previewKind();
        const editing = view === 'canvas';
        const visualPreview = view === 'desktop' || view === 'mobile';
        const inbox = visualPreview && editor.hidden;
        byId('emailEnvelope').hidden = byId('emailInboxBadge').hidden = !inbox;
        byId('emailPreviewSubject').hidden = !inbox;
        canvas.hidden = bar.hidden = view !== 'canvas';
        const source = view === 'rendered' || view === 'text';
        code.setAttribute('aria-label',view === 'rendered' ? 'Rendered HTML' : 'Plain text');
        const empty = result && !result.text.trim() && !/<(?:img|hr)\b/i.test(result.html);
        byId('emailPreviewEmpty').hidden = editing || !empty || view === 'rendered';
        frame.hidden = editing || source || !result || empty;
        frame.toggleAttribute('data-mobile',view === 'mobile');
        code.hidden = !source || !result || (empty && view === 'text');
        if (editing || !result || (empty && view !== 'rendered')) return;
        if (source) code.textContent = view === 'rendered' ? result.html : result.text;
        else {
            // Assigning even identical srcdoc navigates the frame and clears the rendered email.
            const html = previewDocument(result.html);
            if (frame.srcdoc !== html) loadPreview(frame,html);
        }
    }

    const authoring = action => request(url(),{action,template:JSON.stringify(draft)});
    async function refreshCanvas() {
        if (canvas.hidden) return;
        try { await visual.render(() => authoring('canvas')); }
        catch (error) { visual.clear(); status.textContent = error.message; }
    }

    async function preview() {
        if (!draft || !site?.writable) return;
        void refreshCanvas();
        const revision = ++previewRevision;
        try {
            const response = await request(url(),{action:'preview',...details()});
            if (revision !== previewRevision) return;
            result = response;
            byId('emailPreviewSubject').textContent = result.subject || '(No subject)';
            byId('emailSnippet').textContent = result.preheader;
            envelope();
            byId('emailPreviewWarnings').replaceChildren(...result.warnings.map(warning => element('li',warning)));
            byId('emailPlaceholderOptions').replaceChildren(...result.fields.map(field => new Option(field,field)));
            previews();
        } catch (error) {
            if (revision !== previewRevision) return;
            result = null;
            previews();
            byId('emailPreviewSubject').textContent = 'Preview unavailable';
            byId('emailSnippet').textContent = '';
            byId('emailPreviewWarnings').replaceChildren(element('li',error.message));
        }
    }

    function schedule(changed = true, delay = 200) {
        if (changed) { dirty = true; status.textContent = ''; }
        versions.update();
        ++previewRevision;
        clearTimeout(timer);
        timer = setTimeout(preview,delay);
    }

    function move(from,to,action) {
        if (!site?.writable || from === to || !draft.blocks[from] || !draft.blocks[to]) return;
        const [block] = draft.blocks.splice(from,1);
        draft.blocks.splice(to,0,block);
        visual.clear();
        // Keep the actual fields, including expanded rules and unfinished edits.
        const item = blocks.children[from];
        blocks.insertBefore(item,blocks.children[to + (from < to ? 1 : 0)] ?? null);
        renderBlockHeaders();
        selectBlock(to);
        const button = action && item.querySelector(`legend [aria-label="${action}"]:enabled`);
        const control = button || item.querySelector('legend > button');
        if (canvas.hidden || action?.startsWith('Move ')) {
            control.focus({preventScroll:true});
            control.scrollIntoView({block:'nearest'});
        }
        schedule();
    }

    function focusBlock(index) {
        const item = blocks.children[index];
        if (!item) return addBlock.focus();
        selectBlock(index);
        item.scrollIntoView({block:'nearest'});
        (item.querySelector('[contenteditable],textarea') || item.querySelector('input'))?.focus({preventScroll:true});
    }

    function selectBlock(index) {
        if (blocks.children[index]?.hasAttribute('data-selected')) return;
        focus = null;
        visual.highlight(index);
        for (const [i,item] of [...blocks.children].entries()) {
            item.toggleAttribute('data-selected',i === index);
        }
    }

    function renderBlockHeaders() {
        const writable = site?.writable;
        const occurrences = new Map();
        draft.blocks.forEach((block,index) => {
            const count = (occurrences.get(block.type) || 0) + 1;
            occurrences.set(block.type,count);
            const repeated = count > 1 || draft.blocks.some((other,i) => i !== index && other.type === block.type);
            const title = types[block.type] + (repeated ? ' ' + count : '');
            const card = blocks.children[index].firstElementChild;
            const heading = document.createElement('legend');
            heading.append(element('strong',title));
            const last = draft.blocks.length - 1;
            const grip = iconButton('Drag or move block',GripVertical);
            grip.disabled = !writable || last === 0;
            const options = [
                ['Move to top',ArrowUpToLine,0], ['Move up',ArrowUp,index - 1],
                ['Move down',ArrowDown,index + 1], ['Move to bottom',ArrowDownToLine,last],
            ];
            const unavailable = to => !writable || to === index || to < 0 || to > last;
            bindMoveMenu(grip,() => {
                moves.replaceChildren();
                for (const [label,icon,to] of options) {
                    menuOption(moves,label,icon,() => move(index,to)).disabled = unavailable(to);
                }
            });
            if (!grip.disabled) enableBlockDrag(grip,inspector,blocks,index,move);
            heading.prepend(grip);
            const actions = document.createElement('span');
            actions.className = 'compactToolbar';
            for (const [label,icon,to] of options) {
                const button = iconButton(label,icon,() => move(index,to,label));
                button.disabled = unavailable(to);
                actions.append(button);
            }
            const remove = iconButton('Remove',Trash2,() => removeBlock(index));
            remove.disabled = !writable;
            remove.classList.add('danger');
            actions.append(remove);
            heading.append(actions);
            card.querySelector('legend')?.remove();
            card.prepend(heading);
        });
    }

    function renderBlocks(selected = 0) {
        visual.clear();
        focus = null;
        picker.hidePopover();
        moves.hidePopover();
        addBlock.disabled = !site?.writable || draft.blocks.length >= 24;
        addBlock.title = draft.blocks.length >= 24 ? 'Limit of 24 blocks reached' : 'Choose a block to add';
        blocks.replaceChildren();
        const writable = site?.writable;
        draft.blocks.forEach(block => {
            const item = document.createElement('li');
            item.onclick = () => {
                if (item.isConnected) selectBlock(draft.blocks.indexOf(block));
            };
            item.addEventListener('focusin',event => {
                selectBlock(draft.blocks.indexOf(block));
                if (event.target.matches('textarea,input:not([type=checkbox])')) focus = event.target;
            });
            const card = document.createElement('fieldset');
            card.disabled = !writable;
            const addField = (key,label,multiline = false, parent = card) => {
                if (key === 'text' && supportsRich(block)) {
                    const bar = element('div','');
                    bar.className = 'compactToolbar';
                    const field = element('div','');
                    field.dataset.key = key;
                    field.setAttribute('aria-label',label || types[block.type] + ' content');
                    const tools = formatting(bar,type => changeType(draft.blocks.indexOf(block),type),true);
                    tools.activate(field,block);
                    inlineField(field,block,key,tools,() => {
                        visual.sync(draft.blocks.indexOf(block),key);
                        schedule();
                    },() => { focus = field; });
                    field.insertField = tools.insert;
                    parent.append(bar,field);
                    return field;
                }
                const wrapper = element('label',label);
                const input = document.createElement(multiline ? 'textarea' : 'input');
                input.dataset.key = key;
                input.value = block[key] ?? '';
                input.maxLength = key === 'text' ? 4800 : key === 'second' ? 2400 : 1200;
                if (!label) input.setAttribute('aria-label',types[block.type] + ' content');
                if (multiline) input.rows = ['text','html','columns'].includes(block.type) ? 4 : 2;
                input.oninput = () => {
                    block[key] = input.value;
                    visual.sync(draft.blocks.indexOf(block),key);
                    schedule();
                };
                wrapper.append(input);
                parent.append(wrapper);
                return input;
            };
            if (block.type === 'header' || (block.type === 'text' && (block.second || block.artwork))) {
                addField('second','Label above ' + (block.type === 'header' ? 'heading' : 'paragraph') + ' (optional)');
                addField('text',block.type === 'header' ? 'Heading text' : 'Paragraph text',true);
                const art = byId('emailHeadingArt').content.cloneNode(true);
                const selectArt = art.querySelector('select');
                selectArt.value = block.artwork || '';
                selectArt.onchange = () => { block.artwork = selectArt.value; schedule(); };
                card.append(art);
            } else if (block.type === 'highlight') {
                addField('text','Label');
                addField('second','Featured value',true);
            } else if (block.type !== 'divider') addField('text',block.type === 'html' ? 'HTML markup' :
                ['image','logo'].includes(block.type) ? 'Alt text' : '',true);
            if (block.type === 'columns') addField('second','Second column',true);
            if (links.has(block.type)) {
                let linkGroup = card;
                if (block.type === 'footer') {
                    linkGroup = document.createElement('details');
                    linkGroup.open = !!(block.second || block.url);
                    linkGroup.append(element('summary','Footer link'));
                    card.append(linkGroup);
                    addField('second','Link label',false,linkGroup);
                }
                const input = addField('url','URL or dynamic field',false,linkGroup);
                const check = iconButton('Check URL',Link2);
                const output = element('output','');
                const update = () => {
                    output.textContent = '';
                    check.disabled = !/^https:\/\/[^?#{}\s]+$/.test(input.value);
                };
                input.addEventListener('input',update);
                update();
                check.onclick = async () => {
                    const target = input.value;
                    if (!await decide('Send an HTTPS HEAD request from this server to check this public URL?\n' + target,'Check URL',check) || input.value !== target) return;
                    check.disabled = true;
                    output.textContent = 'Checking URL…';
                    try {
                        const response = await request(url(),{action:'checkLink',template:JSON.stringify(draft),index:draft.blocks.indexOf(block),confirm:'1'});
                        if (input.value === target) output.textContent = response.notice;
                    } catch (error) {
                        if (input.value === target) output.textContent = error.message;
                    } finally {
                        if (input.value === target) check.disabled = false;
                    }
                };
                linkGroup.append(check,output);
            }
            const condition = element('label','Rules');
            condition.title = 'Only show this block when a field matches';
            const enabled = document.createElement('input');
            enabled.type = 'checkbox';
            enabled.checked = !!block.when;
            condition.prepend(enabled);
            card.append(condition);
            const when = addField('when','Show when this field');
            const equals = addField('equals','Matches this value');
            when.maxLength = 80;
            equals.maxLength = 240;
            when.parentElement.hidden = equals.parentElement.hidden = !enabled.checked;
            enabled.onchange = () => {
                when.parentElement.hidden = equals.parentElement.hidden = !enabled.checked;
                if (enabled.checked) when.focus();
                else {
                    block.when = block.equals = when.value = equals.value = '';
                    schedule();
                }
            };
            item.append(card);
            blocks.append(item);
        });
        renderBlockHeaders();
        selectBlock(selected);
    }

    function choose(template,record = null,{opening = true, keepSource = false, query = new URLSearchParams()} = {}) {
        saved = record;
        saveAs.hidden = !record;
        draft = structuredClone(template);
        draft.layout ??= 'classic';
        focus = null;
        dirty = false;
        if (!keepSource) sourceEditor.clear();
        if (opening) {
            visual.clear();
            const mode = query.get('mode');
            const custom = draft.customHtml !== undefined;
            const panel = panels.get(query.get('panel')) ?? 'emailContent';
            const source = mode === 'source' || (custom && (mode !== 'blocks' || panel === 'emailContent'));
            html.setAttribute('aria-pressed',String(source));
            const view = mode === 'design' && !custom ? design : modes.find(button =>
                button !== design && (source || button !== rendered) && button.value === query.get('preview'));
            for (const button of modes) button.setAttribute('aria-pressed',String(button === (view ?? formats.firstElementChild)));
            mailDetail(studio,visible => {
                library.hidden = visible;
                studio.hidden = !visible;
                if (!visible) { versions.close(); status.textContent = ''; }
            },null,address);
            library.hidden = true;
            studio.hidden = false;
            status.textContent = '';
            result = null;
            const time = byId('emailEnvelope').querySelector('time');
            const now = new Date();
            time.dateTime = now.toISOString();
            time.textContent = now.toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
            tool(panel);
            previews();
            envelope();
            byId('emailPreviewSubject').textContent = 'Loading preview…';
            byId('emailSnippet').textContent = '';
            byId('emailPreviewWarnings').replaceChildren();
            code.textContent = '';
            inspector.scrollTop = 0;
            tools.querySelector('[aria-pressed=true]').focus();
        }
        for (const key of properties) model.elements.namedItem(key).value = draft[key];
        hex.value = accent.value;
        const index = opening ? 0 : selected();
        renderBlocks(Math.max(0,Math.min(index,draft.blocks.length - 1)));
        customMode();
        if (sourceActive() && !keepSource) void openSource();
        syncAddress();
        schedule(false,0);
    }

    function resume() {
        const query = new URLSearchParams(location.search);
        const key = mailTemplateFromUrl();
        if (!studio.hidden) return syncAddress();
        if (key === null || library.closest('[hidden]')) return;
        void operate(async () => {
            const current = () => !library.closest('[hidden]') && mailTemplateFromUrl() === key;
            try {
                // A previous browser entry can refer to a different, unmounted template.
                if (dirty && !await canReplace()) {
                    if (current()) history.replaceState({...history.state,detail:null},'',document.querySelector('[data-mail-view=templates]').href);
                    return;
                }
                if (!current()) return;
                if (designs.has(key)) {
                    starter = key;
                    choose(designs.get(key),null,{query});
                } else {
                    if (!/^[a-f0-9]{32}$/.test(key)) throw new Error('Invalid template link.');
                    const record = await request(url({template:key}));
                    if (current()) choose(record.template,record,{query});
                }
            } catch (error) {
                if (!current()) return;
                mailDetail(studio,null);
                throw error;
            }
        });
    }

    async function reload() {
        const path = folder;
        const list = await request(url({samples:'1',gallery:'1',starters:byId('emailGallery').childElementCount ? '0' : '1'}));
        if (path !== folder) return;
        reuse.replaceChildren(new Option('Choose a template',''),...list.templates.map(item => new Option(item.name,item.id)));
        section.replaceChildren();
        append.disabled = color.disabled = true;
        renderLibrary(list.templates,list.starters);
        byId('emailReuse').hidden = byId('emailSettings').hidden || !list.templates.length || draft?.customHtml !== undefined;
        const sample = samples.value;
        samples.replaceChildren(new Option('Example submission',''),...list.samples.map(item => new Option(item.form + ' · ' + item.id,item.id)));
        if (list.samples.some(item => item.id === sample)) samples.value = sample;
    }

    async function operate(work) {
        if (!site?.writable || busy) return;
        const controls = [byId('emailSaveDraft'),saveAs,byId('emailVersion')];
        busy = library.inert = true;
        for (const control of controls) control.disabled = true;
        studio.setAttribute('aria-busy','true');
        try { await work(); }
        catch (error) { status.textContent = error.message; }
        finally {
            busy = library.inert = false;
            for (const control of controls) control.disabled = false;
            studio.removeAttribute('aria-busy');
        }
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
                draft.accent = hex.value = accent.value = template.accent;
                schedule();
            };
            append.onclick = () => {
                const add = section.value === '' ? template.blocks : [template.blocks[Number(section.value)]];
                if (draft.blocks.length + add.length > 24) {
                    status.textContent = 'Templates can contain up to 24 blocks.';
                    return;
                }
                draft.blocks.push(...structuredClone(add));
                const first = draft.blocks.length - add.length;
                renderBlocks(first);
                tool('emailContent');
                focusBlock(first);
                schedule();
                status.textContent = 'Section added.';
            };
        } catch (error) { status.textContent = error.message; }
    };
    name.oninput = model.oninput = event => {
        const key = event.target.name;
        if (!properties.includes(key)) return;
        if (key === 'accent') hex.value = accent.value;
        draft[key] = event.target.value;
        schedule();
    };
    model.addEventListener('focusin',event => {
        if (['subject','preheader','text'].includes(event.target.name)) focus = event.target;
    });
    byId('emailGenerateText').onclick = () => operate(async () => {
        if (draft.text && !await decide('Replace the current plain text override?', 'Replace text')) return;
        if (draft.blocks.some(block => block.when) && !await decide('A static text override omits conditional blocks. Continue?', 'Generate text')) return;
        const current = previewRevision;
        const {text} = await request(url(),{action:'editableText',...details()});
        if (current !== previewRevision) return;
        const input = model.elements.namedItem('text');
        input.value = draft.text = text;
        input.focus();
        schedule();
    });
    byId('emailInsertField').onclick = () => {
        const content = blocks.querySelector('li[data-selected] [contenteditable],li[data-selected] textarea');
        const fallback = content && !byId('emailContent').hidden ? content : model.elements.namedItem('subject');
        const target = focus?.isConnected && focus.getClientRects().length ? focus : fallback;
        const key = byId('emailPlaceholder').value.trim();
        if (!/^[a-z][a-z0-9_.-]*$/i.test(key)) return;
        if (target.insertField) return target.insertField('{{' + key + '}}');
        if (target.name === 'subject') tool('emailSettings');
        target.setRangeText('{{' + key + '}}',target.selectionStart,target.selectionEnd,'end');
        target.dispatchEvent(new Event('input',{bubbles:true}));
        target.focus();
    };
    async function save(action,extra = {}) {
        status.textContent = '';
        if (action === 'save' && draft.customHtml !== undefined && !draft.customHtml.trim()) {
            throw new Error('Add HTML content or restore the original blocks.');
        }
        const submitted = JSON.stringify(draft);
        const payload = action === 'save' ? {template:submitted} : {};
        const record = await request(url(),{action,id:saved?.id ?? '',version:saved?.version ?? 0,...payload,...extra});
        if (submitted === JSON.stringify(draft)) {
            // Saving the same document should leave the caret, scroll position and undo stack intact.
            choose(record.template,record,{opening:action === 'restore' && !studio.hidden,keepSource:action === 'save' && sourceActive()});
        } else {
            saved = record;
            saveAs.hidden = false;
            versions.update();
            syncAddress();
        }
        onSaved();
        await reload();
    }
    model.onsubmit = event => {
        event.preventDefault();
        const extra = {};
        if (event.submitter === saveAs && saved) {
            const copy = {...draft};
            if (copy.name.trim() === saved.template.name) {
                const original = saved.template.name.replace(/^(?:Copy(?: \d+)? of )+/, '');
                const names = new Set([...reuse.options].map(option => option.text));
                copy.name = 'Copy of ' + original;
                for (let n = 2; names.has(copy.name); n++) copy.name = 'Copy ' + n + ' of ' + original;
            }
            Object.assign(extra,{id:'',version:0,template:JSON.stringify(copy)});
        }
        void operate(() => save('save',extra));
    };
    samples.onchange = () => schedule(false);
    byId('emailSampleLogo').oninput = () => schedule(false);
    byId('emailSampleSite').oninput = () => schedule(false);
    async function openSource() {
        try {
            const custom = draft.customHtml !== undefined;
            await sourceEditor.open(() => draft.fullDocument
                ? {html:draft.customHtml} : authoring('document'), !custom);
        }
        catch (error) { status.textContent = error.message; }
    }
    // Preview formats are independent of the source pane. Keep Ace mounted across format changes.
    function show(button) {
        if (button === design && sourceActive()) {
            html.setAttribute('aria-pressed','false');
            sourceEditor.clear();
            tool('emailContent');
        }
        for (const choice of modes) choice.setAttribute('aria-pressed',String(choice === button));
        previews();
        syncAddress();
        if (focus?.ownerDocument !== document) focus = null;
        if (button === design) void refreshCanvas();
        else visual.clear();
    }
    function toggleSource() {
        const opening = editor.hidden;
        const load = opening && !sourceActive();
        html.setAttribute('aria-pressed',String(opening));
        tool(!opening && draft.customHtml !== undefined ? 'emailSettings' : 'emailContent');
        const mobile = formats.querySelector('[value=mobile]');
        show(mobile.getAttribute('aria-pressed') === 'true' ? mobile : formats.firstElementChild);
        if (load) void openSource();
        if (!opening) sourceEditor.clear();
    }
    html.onclick = toggleSource;
    for (const button of modes) button.onclick = () => {
        if (button === design && button.getAttribute('aria-pressed') === 'true') {
            show(formats.firstElementChild);
        } else show(button);
    };
    byId('emailEditRich').onclick = () => {
        if (design.disabled) toggleSource();
        else {
            tool('emailContent');
            show(design);
        }
        (design.disabled ? editor : canvas).scrollIntoView({block:'nearest'});
    };
    byId('emailResetSource').onclick = async event => {
        if (!await decide('Discard custom HTML and restore the original blocks?', 'Restore blocks',event.currentTarget)) return;
        delete draft.customHtml;
        delete draft.fullDocument;
        customMode();
        show(design);
        schedule();
    };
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

    return {
        init(path,settings) {
            folder = path;
            site = settings;
            if (!settings.writable) return;
            senderOptions(test,settings);
            if (draft) envelope();
            void operate(reload).then(resume);
        },
        resume,
        refresh() {
            if (!studio.hidden && draft) schedule(false);
            else void operate(reload);
        },
    };
}
