/**
 * Bind the right-hand inspector to the Fabric selection. Text and annotations
 * remain independent objects with editable handles and explicit layer order.
 */
import { Rect, Ellipse, Triangle, Path, IText, PencilBrush, Color } from 'fabric';
import { byId, notify } from '../Shared/js/api.js';
import { lock } from './project.js';

export function enableTools(canvas, {commit, selectMode, add, size}) {
    const value = id => byId(id).value;
    const color = () => value('color');
    const stroke = () => Math.min(150,Math.max(1,Number(value('brushSize')) || 1));
    const active = () => canvas.getActiveObject();
    const pressed = id => byId(id).getAttribute('aria-pressed') === 'true';
    function pencil() {
        const brush = new PencilBrush(canvas);
        const marker = value('brush') === 'Highlighter';
        brush.color = color() + (marker ? '66' : '');
        brush.width = stroke() * (marker ? 3 : 1);
        if (value('brush') === 'Dashed') brush.strokeDashArray = [stroke()*2,stroke()*1.5];
        canvas.freeDrawingBrush = brush;
    }
    byId('brush').onchange = pencil;
    byId('brushSize').onchange = () => {
        pencil();
        if (!canvas.isDrawingMode && active()?.stroke) {
            active().set('strokeWidth',stroke());
            commit();
        }
    };
    byId('color').onchange = () => {
        pencil();
        const object = active();
        if (object && object.type !== 'image' && !object.isType('ActiveSelection')) {
            object.set(object.stroke ? 'stroke' : 'fill',color());
            commit();
        }
    };
    function typography() {
        return {fontSize:Math.min(1024,Math.max(1,Number(value('textSize')) || 12)),
            fontFamily:value('font'),fontWeight:pressed('bold') ? 'bold' : 'normal',
            fontStyle:pressed('italic') ? 'italic' : 'normal',underline:pressed('underline')};
    }
    function restyle() {
        if (active() instanceof IText) {
            active().set(typography());
            active().setCoords();
            commit();
        }
    }
    for (const id of ['bold','italic','underline']) {
        byId(id).onclick = () => {
            byId(id).setAttribute('aria-pressed',String(!pressed(id)));
            restyle();
        };
    }
    byId('font').onchange = byId('textSize').onchange = restyle;
    function caption(watermark) {
        const text = value('caption').trim();
        if (!text) { byId('caption').focus(); return notify('Enter text first.',true); }
        const {width,height} = size();
        const label = new IText(text,{...typography(),fill:color(),left:width/2,top:height/2,
            angle:watermark ? -20 : 0,opacity:watermark ? 0.42 : 1,label:watermark ? 'Watermark' : 'Text'});
        label.scale(Math.min(1,width*0.95/label.width,height*0.95/label.height));
        add([label]);
    }
    byId('addText').onclick = () => caption(false);
    byId('watermark').onclick = () => caption(true);
    for (const button of document.querySelectorAll('[data-shape]')) button.onclick = () => {
        const label = button.dataset.shape;
        const {width,height} = size();
        const w = width*0.45, h = height*0.4;
        const opts = {label,left:width/2,top:height/2,strokeWidth:stroke(),stroke:color(),fill:null};
        const head = Math.min(w/3,h/2);
        const arrow = label === 'Arrow' ? ' M ' + (w-head) + ' ' + -head + ' L ' + w + ' 0 L ' + (w-head) + ' ' + head : '';
        const object = label === 'Rectangle' ? new Rect({...opts,width:w,height:h}) :
            label === 'Triangle' ? new Triangle({...opts,width:w,height:h}) :
            label === 'Ellipse' ? new Ellipse({...opts,rx:w/2,ry:h/2}) :
            new Path('M 0 0 L ' + w + ' 0' + arrow,opts);
        add([object]);
    };

    function action(name, click) {
        const button = document.createElement('button');
        button.textContent = name;
        button.onclick = click;
        return button;
    }
    function sync() {
        const selected = canvas.getActiveObjects();
        const object = active();
        const layers = byId('layers');
        layers.replaceChildren();
        for (const layer of canvas.getObjects().reverse()) {
            if (layer.excludeFromExport) continue;
            const row = document.createElement('div');
            const title = (layer.label || layer.type) + (layer.text ? ' · ' + layer.text.slice(0,18) : '');
            const choose = action(title, () => {
                selectMode();
                canvas.setActiveObject(layer);
                canvas.requestRenderAll();
            });
            choose.disabled = !!layer.locked || !layer.visible;
            choose.classList.toggle('selected',selected.includes(layer));
            row.append(choose,action(layer.visible ? 'Hide' : 'Show',() => {
                canvas.discardActiveObject();
                layer.set('visible',!layer.visible);
                commit();
            }),action(layer.locked ? 'Unlock' : 'Lock',() => {
                canvas.discardActiveObject();
                lock(layer,!layer.locked);
                commit();
            }));
            layers.append(row);
        }
        for (const id of ['raise','lower','duplicate','opacity']) byId(id).disabled = selected.length !== 1;
        byId('removeLayer').disabled = !selected.length;
        byId('opacity').value = (object?.opacity ?? 1)*100;
        if (object instanceof IText) {
            byId('font').value = object.fontFamily;
            byId('textSize').value = object.fontSize;
            byId('bold').setAttribute('aria-pressed',String(object.fontWeight === 'bold'));
            byId('italic').setAttribute('aria-pressed',String(object.fontStyle === 'italic'));
            byId('underline').setAttribute('aria-pressed',String(!!object.underline));
        }
        const ink = object?.stroke || object?.fill;
        if (typeof ink === 'string' && object.type !== 'image') byId('color').value = '#' + new Color(ink).toHex();
    }
    for (const event of ['selection:created','selection:updated','selection:cleared']) canvas.on(event,sync);
    byId('opacity').oninput = () => {
        active()?.set('opacity',Number(value('opacity'))/100);
        canvas.requestRenderAll();
    };
    byId('opacity').onchange = commit;
    byId('raise').onclick = () => { if (canvas.bringObjectForward(active())) commit(); };
    byId('lower').onclick = () => { if (canvas.sendObjectBackwards(active())) commit(); };
    byId('duplicate').onclick = async () => {
        const copy = await active().clone(['label','effects']);
        copy.set({left:copy.left+5,top:copy.top+5});
        add([copy]);
    };
    byId('removeLayer').onclick = () => {
        const selection = canvas.getActiveObjects();
        canvas.discardActiveObject();
        canvas.remove(...selection);
        commit();
    };
    return {sync,pencil};
}
