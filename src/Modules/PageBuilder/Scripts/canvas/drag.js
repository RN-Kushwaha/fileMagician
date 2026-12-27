import { readIconLayout } from '../components/elementIcons.js';
import { setFieldIcon } from '../components/inlineFields.js';

export function mountDrag({ model, activeBlocks, canvas, dropLine, insert, move, openIconOptions, outline,
    preview, remember, sourceOnly, syncSource, updatePreview }) {
    let drag;
    let iconDropTarget;
    function startDrag(event, item) {
        drag = item;
        if (item.fieldDrop) event.dataTransfer.setData('application/x-filemagician-field','field');
        else event.dataTransfer.setData('application/x-filemagician-block','block');
        event.dataTransfer.effectAllowed = item.moving || Object.hasOwn(item,'index') ? 'move' : 'copy';
        document.body.dataset.dragging = '';
    }
    function previewDrop(event, show = false, inFrame = false) {
        const frame = preview.getBoundingClientRect();
        const y = inFrame ? event.clientY : event.clientY - frame.top;
        const blocks = [...(preview.contentDocument?.querySelector('main')?.children ?? [])];
        const index = blocks.findIndex(block => {
            const box = block.getBoundingClientRect();
            return y < box.top + box.height / 2;
        });
        if (show) {
            const edge = index < 0 ? blocks.at(-1)?.getBoundingClientRect().bottom : blocks[index].getBoundingClientRect().top;
            const top = Math.max(frame.top + 2, Math.min(frame.bottom - 2, frame.top + (edge ?? 18)));
            const stage = canvas.getBoundingClientRect();
            dropLine.style.top = top - stage.top + 'px';
            dropLine.style.left = frame.left - stage.left + 'px';
            dropLine.style.width = frame.width + 'px';
            dropLine.hidden = false;
        }
        return index < 0 ? activeBlocks().length : index;
    }

    function formDropPosition(event) {
        const frame = preview.getBoundingClientRect();
        const y = event.clientY - frame.top;
        const x = event.clientX - frame.left;
        const form = preview.contentDocument?.querySelector('main')?.children[model.selected]?.querySelector('form.contactForm');
        if (!form) return;
        const box = form.getBoundingClientRect();
        if (x < box.left || x > box.right || y < box.top || y > box.bottom) return;
        const slots = [...form.querySelectorAll('.formFieldSlot')];
        const next = slots.find(slot => {
            const rect = slot.getBoundingClientRect();
            return !slot.hidden && (y < rect.top || (y < rect.bottom && x < rect.left + rect.width / 2));
        });
        const target = (next ?? form.querySelector('button.button')).getBoundingClientRect();
        const stage = canvas.getBoundingClientRect();
        dropLine.style.top = frame.top - stage.top + target.top - 4 + 'px';
        dropLine.style.left = frame.left - stage.left + target.left + 'px';
        dropLine.style.width = target.width + 'px';
        dropLine.hidden = false;
        return next ? slots.indexOf(next) : slots.length;
    }

    function dragOverCanvas(event, inFrame = false) {
        if (!drag) return;
        event.preventDefault();
        if (drag.fieldDrop) {
            dropLine.hidden = formDropPosition(event) === undefined;
            return;
        }
        if (showIconDropTarget(event,inFrame)) {
            delete canvas.dataset.drop;
            dropLine.hidden = true;
            return;
        }
        canvas.dataset.drop = '';
        const y = inFrame ? event.clientY : event.clientY - preview.getBoundingClientRect().top;
        if (y < 26 || y > preview.clientHeight - 26) preview.contentWindow?.scrollBy(0,y < 26 ? -18 : 18);
        previewDrop(event,true,inFrame);
    }

    function showIconDropTarget(event, inFrame) {
        iconDropTarget?.removeAttribute('data-icon-drop');
        iconDropTarget = undefined;
        if (!drag?.icon || sourceOnly()) return null;
        const frame = preview.getBoundingClientRect();
        const x = inFrame ? event.clientX : event.clientX - frame.left - preview.clientLeft;
        const y = inFrame ? event.clientY : event.clientY - frame.top - preview.clientTop;
        const hit = preview.contentDocument?.elementFromPoint(x,y);
        const field = hit?.closest('[data-icon-slot]')
            ?? hit?.closest('h1,h2,h3,h4,.button,a,summary')?.querySelector('[data-icon-slot]');
        if (field) {
            iconDropTarget = field;
            field.setAttribute('data-icon-drop','');
        }
        return field;
    }

    function dropAt(event,index) {
        if (!drag) return;
        event.preventDefault();
        const item = drag;
        endDrag();
        if (item.fieldDrop) return;
        if (Object.hasOwn(item,'index')) move(item.index,index - Number(item.index < index));
        else insert(item.create(),index,false,item.assets);
    }

    canvas.ondragover = event => dragOverCanvas(event);
    canvas.ondragleave = event => {
        if (!canvas.contains(event.relatedTarget)) {
            delete canvas.dataset.drop;
            dropLine.hidden = true;
            iconDropTarget?.removeAttribute('data-icon-drop');
            iconDropTarget = undefined;
        }
    };
    canvas.ondrop = event => {
        if (drag?.fieldDrop) {
            event.preventDefault();
            const apply = drag.fieldDrop;
            const index = formDropPosition(event);
            endDrag();
            if (index !== undefined) apply(index);
            return;
        }
        const field = showIconDropTarget(event,false);
        const section = field?.closest('main > section');
        if (section) {
            const index = [...section.parentElement.children].indexOf(section);
            event.preventDefault();
            const icon = drag.icon;
            const doc = field.ownerDocument;
            const frame = preview.getBoundingClientRect();
            const x = event.clientX - frame.left - preview.clientLeft;
            const y = event.clientY - frame.top - preview.clientTop;
            const range = doc.createRange();
            range.selectNodeContents(field);
            const point = doc.caretPositionFromPoint?.(x,y);
            const caret = point ? {node:point.offsetNode,offset:point.offset} : doc.caretRangeFromPoint?.(x,y);
            const node = caret?.node ?? caret?.startContainer;
            const count = Array.from(field.textContent).length;
            const rect = field.getBoundingClientRect();
            const progress = (x - rect.left) / Math.max(1,rect.width);
            let offset = Math.max(0,Math.min(count,Math.round(progress * count)));
            if (node && field.contains(node)) {
                range.setEnd(node,caret.offset ?? caret.startOffset);
                offset = Array.from(range.toString()).length;
            }
            endDrag();
            remember();
            const block = activeBlocks()[index], key = field.dataset.field;
            if (setFieldIcon(block,key,icon)) {
                (block.iconLayout ??= {})[key] = readIconLayout({...block.iconLayout?.[key],offset,
                    position:offset === 0 ? 'before' : offset >= count ? 'after' : 'inside'});
                openIconOptions(index,key);
                syncSource(true);
                updatePreview();
            }
            return;
        }
        dropAt(event,previewDrop(event));
    };
    outline.ondragover = event => {
        if (!drag || drag.fieldDrop) return;
        event.preventDefault();
        outline.dataset.drop = '';
    };
    outline.ondragleave = event => {
        if (!outline.contains(event.relatedTarget)) delete outline.dataset.drop;
    };
    outline.ondrop = event => {
        const row = event.target.closest('li[data-index]');
        const bounds = row?.getBoundingClientRect();
        dropAt(event,row ? Number(row.dataset.index) + Number(event.clientY > bounds.top + bounds.height / 2) : activeBlocks().length);
    };
    function endDrag() {
        drag = undefined;
        iconDropTarget?.removeAttribute('data-icon-drop');
        iconDropTarget = undefined;
        dropLine.hidden = true;
        delete document.body.dataset.dragging;
        delete canvas.dataset.drop;
        delete outline.dataset.drop;
    }
    document.addEventListener('dragend',endDrag);
    function beginMove(index) { drag = {index}; }
    return { dragOverCanvas, dropAt, endDrag, previewDrop, startDrag, beginMove };
}
