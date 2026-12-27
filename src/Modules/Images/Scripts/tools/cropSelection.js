import { byId } from '../../../../Shared/Scripts/api.js';
import { isFixedCrop, isShapedCrop, paths } from './cropMasks.js';

const clamp = (n, min, max) => Math.max(min, Math.min(n, max));
const corners = {nw:[0,0], ne:[1,0], se:[1,1], sw:[0,1]};
const edges = {n:[.5,0], e:[1,.5], s:[.5,1], w:[0,.5]};

export function setupCropSelection(canvas, {size, active, apply, cancel}) {
    const form = byId('cropSettings');
    const choices = form.querySelectorAll('[data-crop-shape]');
    const wField = byId('cropWidth'), hField = byId('cropHeight');
    const xField = byId('cropX'), yField = byId('cropY');
    const submit = byId('applyCrop');
    let shape = 'rectangle', frame, drag, positioned;

    function centered(w, h) {
        const {width, height} = size();
        return {left:Math.floor((width-w)/2), top:Math.floor((height-h)/2), w,h};
    }
    function fit(box) {
        const {width, height} = size();
        return {...box, left:clamp(box.left, 0, width-box.w), top:clamp(box.top, 0, height-box.h)};
    }
    function fields(box) {
        const {width, height} = size();
        const side = Math.min(width, height);
        wField.max = isFixedCrop(shape) ? side : width;
        hField.max = isFixedCrop(shape) ? side : height;
        xField.max = width - box.w;
        yField.max = height - box.h;
        wField.value = box.w;
        hField.value = box.h;
        xField.value = box.left;
        yField.value = box.top;
    }
    function update(box) {
        frame = box;
        if (frame) fields(frame);
        submit.disabled = !frame;
        canvas.requestRenderAll();
    }
    function reset() {
        frame = drag = null;
        positioned = false;
        const {width, height} = size();
        const side = Math.min(width,height);
        fields(isFixedCrop(shape) ? centered(side,side) : centered(width,height));
        submit.disabled = true;
    }

    for (const button of choices) button.onclick = () => {
        shape = button.dataset.cropShape;
        for (const choice of choices) choice.setAttribute('aria-pressed', String(choice === button));
        const {width, height} = size();
        const box = frame ?? centered(width,height);
        const side = Math.min(box.w,box.h);
        update(isFixedCrop(shape) ? fit({
            left:Math.floor(box.left + (box.w-side)/2), top:Math.floor(box.top + (box.h-side)/2), w:side, h:side
        }) : box);
    };
    form.oninput = ({target}) => {
        if (target === wField || target === hField) {
            if (isFixedCrop(shape)) (target === wField ? hField : wField).value = target.value;
            if (!wField.validity.valid || !hField.validity.valid) return;
            const w = wField.valueAsNumber, h = hField.valueAsNumber;
            const position = positioned && frame
                ? fit({...frame,w,h}) : centered(w,h);
            frame = position;
            xField.max = size().width-w;
            yField.max = size().height-h;
            xField.value = frame.left;
            yField.value = frame.top;
        } else if ((target === xField || target === yField) && form.checkValidity()) {
            positioned = true;
            frame = {left:xField.valueAsNumber, top:yField.valueAsNumber, w:wField.valueAsNumber, h:hField.valueAsNumber};
        }
        submit.disabled = !frame;
        canvas.requestRenderAll();
    };
    form.onsubmit = event => {
        event.preventDefault();
        if (frame && !drag) apply(frame, shape);
    };
    byId('cancelCrop').onclick = cancel;

    function handles() {
        const positions = isFixedCrop(shape) ? corners : {...corners, ...edges};
        return Object.entries(positions).map(([name,[x,y]]) =>
            [name, frame.left + frame.w*x, frame.top + frame.h*y]);
    }
    function targetAt(point) {
        if (!frame) return 'new';
        const reach = 9 / canvas.getZoom();
        const handle = handles().find(([,x,y]) => Math.abs(point.x-x) <= reach && Math.abs(point.y-y) <= reach);
        if (handle) return handle[0];
        return point.x >= frame.left && point.x <= frame.left+frame.w
            && point.y >= frame.top && point.y <= frame.top+frame.h ? 'move' : 'new';
    }
    function resize(point, {box, target}) {
        const {width, height} = size();
        const dx = target.includes('w') ? -1 : Number(target.includes('e'));
        const dy = target.includes('n') ? -1 : Number(target.includes('s'));
        const x = box.left + (dx < 0 ? box.w : 0);
        const y = box.top + (dy < 0 ? box.h : 0);
        const maxW = dx < 0 ? x : width-x;
        const maxH = dy < 0 ? y : height-y;
        let w = dx ? clamp((point.x-x)*dx,1,maxW) : box.w;
        let h = dy ? clamp((point.y-y)*dy,1,maxH) : box.h;
        if (isFixedCrop(shape)) {
            const side = Math.abs(w-box.w) >= Math.abs(h-box.h) ? w : h;
            w = h = Math.min(side,maxW,maxH);
        }
        return {left:x - (dx < 0 ? w : 0), top:y - (dy < 0 ? h : 0), w,h};
    }
    function pointOnImage({x,y}) {
        const {width, height} = size();
        return {x:clamp(Math.round(x),0,width), y:clamp(Math.round(y),0,height)};
    }
    function moveFrame(scenePoint) {
        const point = pointOnImage(scenePoint);
        const {start, box, target} = drag;
        if (target === 'move') return fit({...box,left:box.left+point.x-start.x,top:box.top+point.y-start.y});
        if (target !== 'new') return resize(point, drag);
        let w = Math.abs(point.x-start.x), h = Math.abs(point.y-start.y);
        if (isFixedCrop(shape)) w = h = Math.min(w,h);
        return w && h ? {left:start.x-(point.x < start.x ? w : 0),top:start.y-(point.y < start.y ? h : 0),w,h} : box;
    }
    canvas.on('mouse:down', ({e, scenePoint}) => {
        if (!active() || (e.button ?? 0) !== 0) return;
        canvas.upperCanvasEl.focus({preventScroll:true});
        drag = {start:pointOnImage(scenePoint), box:frame, target:targetAt(scenePoint)};
    });
    canvas.on('mouse:move', ({scenePoint}) => {
        if (!active()) return;
        if (drag) {
            const box = moveFrame(scenePoint);
            if (box) {
                positioned = true;
                update(box);
            }
        }
        const target = drag?.target ?? targetAt(scenePoint);
        canvas.setCursor(target === 'new' ? 'crosshair' : target === 'move' ? 'move' : target + '-resize');
    });
    canvas.on('mouse:up', ({scenePoint}) => {
        if (!drag) return;
        const box = moveFrame(scenePoint);
        if (box && box !== drag.box) positioned = true;
        drag = null;
        update(box);
    });
    canvas.on('after:render', ({ctx}) => {
        if (!active() || !frame || ctx.canvas !== canvas.lowerCanvasEl) return;
        const {left,top,w,h} = frame;
        const outline = new Path2D();
        outline.addPath(paths[shape], new DOMMatrix([w,0,0,h,left,top]));
        const pixel = 1 / canvas.getZoom();
        ctx.save();
        ctx.transform(...canvas.viewportTransform);
        ctx.fillStyle = '#519eff33';
        ctx.fill(outline);
        ctx.lineWidth = pixel;
        ctx.strokeStyle = '#173a69';
        if (isShapedCrop(shape)) ctx.stroke(outline);
        ctx.strokeRect(left,top,w,h);
        ctx.setLineDash([4*pixel,3*pixel]);
        ctx.strokeStyle = '#fff';
        if (isShapedCrop(shape)) ctx.stroke(outline);
        ctx.strokeRect(left,top,w,h);
        ctx.setLineDash([]);
        ctx.fillStyle = '#fff';
        ctx.strokeStyle = '#173a69';
        const handle = 7*pixel;
        for (const [,x,y] of handles()) {
            ctx.fillRect(x-handle/2,y-handle/2,handle,handle);
            ctx.strokeRect(x-handle/2,y-handle/2,handle,handle);
        }
        ctx.restore();
    });

    function handleKey(event) {
        if (event.key === 'Escape') {
            cancel();
            return true;
        }
        const onCanvas = event.target === canvas.upperCanvasEl || event.target === document.body;
        const inFields = form.contains(event.target) && event.target.matches('input');
        if (event.key === 'Enter' && (onCanvas || inFields) && frame) {
            form.requestSubmit(submit);
            return true;
        }
        const step = event.shiftKey ? 10 : 1;
        const offsets = {ArrowLeft:[-step,0], ArrowRight:[step,0], ArrowUp:[0,-step], ArrowDown:[0,step]};
        if (!frame || drag || !onCanvas || !Object.hasOwn(offsets,event.key)) return false;
        const [dx,dy] = offsets[event.key];
        positioned = true;
        update(fit({...frame,left:frame.left+dx,top:frame.top+dy}));
        return true;
    }
    return {reset, handleKey};
}
