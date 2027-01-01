import { bindCanvas } from '../../../PageBuilder/Scripts/canvas/canvasControls.js';
import { enableBlockDrag } from './blockControls.js';
import { formatting, inlineField, populate, supportsRich } from './inline.js';
import { loadPreview, previewDocument } from './library.js';

const controls = `<style>
:root{--accent:#2563eb;--wash:#eaf2ff}
.sheet{overflow:visible!important}
section{position:relative}
section:hover,section:focus-within,section[selected]{outline:2px solid var(--accent);outline-offset:-2px}
[data-block-controls]{position:absolute;top:-16px;right:2px;z-index:2;display:flex;background:white;color:#213358;box-shadow:0 1px 6px #1234;border-radius:6px;opacity:0}
section:is(:hover,:focus-within,[selected]) [data-block-controls]{opacity:1}
button{background:transparent;border:none;color:inherit;width:28px;height:28px;cursor:pointer;padding:5px}
button:hover{background:var(--wash)}
button:disabled{opacity:.4}
button svg{width:16px;height:16px;pointer-events:none}
[data-block-grip]{touch-action:none;cursor:grab}
[data-field]{cursor:text;white-space:pre-wrap}
[data-field]:empty:before{content:"Enter text";opacity:.6}
[data-field]:focus{outline:1px dashed var(--accent);outline-offset:2px}
@media(max-width:520px){main{padding-top:18px}}
</style>`;

export function designCanvas(frame,bar,{draft,selected,select,move,remove,duplicate,changeType,update,activeField}) {
    let main, revision = 0, current, signature;
    const toolbar = formatting(bar,type => changeType(current,type));
    function highlight(index,scroll = false) {
        if (!main || frame.hidden) return;
        const section = main.children[index];
        const block = draft().blocks[index];
        if (!section || !block) return;
        main.querySelector('[selected]')?.removeAttribute('selected');
        section.setAttribute('selected','');
        current = index;
        const field = section.querySelector('[data-field=text]');
        toolbar.activate(supportsRich(block) ? field : null,block);
        if (scroll) section.scrollIntoView({block:'nearest'});
    }
    function sync(index,key) {
        const field = main?.children[index]?.querySelector('[data-field=' + key + ']');
        if (field) populate(field,draft().blocks[index],key);
    }
    function clear() {
        ++revision;
        main = signature = null;
        frame.onload = null;
        frame.inert = true;
        toolbar.activate(null);
    }
    async function render(request) {
        const model = draft();
        const shape = JSON.stringify([model.layout,model.accent,model.blocks.map(b =>
            [b.type,b.artwork,!!b.second,!!b.url,['image','logo'].includes(b.type) && b.text])]);
        if (shape === signature) return;
        clear();
        signature = shape;
        const token = revision;
        const {html} = await request();
        if (token !== revision) return;
        frame.onload = () => {
            if (token !== revision) return;
            const doc = frame.contentDocument;
            main = doc.querySelector('main');
            if (!main || main.children.length !== model.blocks.length) return;
            doc.onclick = doc.onauxclick = event => { if (event.target.closest('a')) event.preventDefault(); };
            doc.onselectionchange = toolbar.remember;
            bindCanvas(main,{
                select:index => { select(index); highlight(index); },
                move,remove,duplicate,canDuplicate:model.blocks.length < 24,
                bindGrip(grip,index) {
                    grip.disabled = model.blocks.length < 2;
                    // Keep the browser from starting a native selection drag inside the frame.
                    grip.addEventListener('pointerdown',event => event.preventDefault());
                    if (!grip.disabled) enableBlockDrag(grip,doc.scrollingElement,main,index,move);
                },
                bindField(field,index) {
                    const block = model.blocks[index];
                    const key = field.dataset.field;
                    field.setAttribute('aria-label',key === 'text' ? block.type + ' content' : block.type + ' secondary text');
                    inlineField(field,block,key,toolbar,() => update(index,key),() => {
                        select(index);
                        highlight(index);
                        if (key === 'text' && supportsRich(block)) activeField(field);
                    });
                    field.insertField = toolbar.insert;
                },
            });
            frame.inert = false;
            highlight(selected(),true);
        };
        loadPreview(frame,previewDocument(html).replace('</head>',controls + '</head>'));
    }
    return {clear,render,highlight,sync};
}
