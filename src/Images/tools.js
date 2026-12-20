/**
 * Bind the right-hand inspector to the Fabric selection. Text and annotations
 * remain independent objects with editable handles and explicit layer order.
 */
import { ActiveSelection, FabricImage, Group, Rect, Ellipse, Triangle, Path, Line, IText, PencilBrush, Point, Color } from 'fabric';
import { createElement, ArrowDown, ArrowUp, Bold, Box, Copy, Crop, Eye, EyeOff, FlipHorizontal2, FlipVertical2,
    Group as GroupIcon, Image, Italic, Lock, LockOpen, MousePointer2, Pencil, RotateCw, SlidersHorizontal, Trash2, Type, Underline, Ungroup } from 'lucide';
import { byId, notify } from '../Shared/js/api.js';
import { binding, shortcutAction, shortcutLabel } from '../Shared/js/keybindings.js';
import { dismissContextMenu } from '../Shared/js/overlay-motion.js';
import { groupAsset, lock, sceneUsage, PROJECT_GROUP_DEPTH, PROJECT_LAYER_LIMIT } from './project.js';
import { canFillShape, shapePaint } from './shapeFinish.js';

export function enableTools(canvas, {commit, selectMode, add, size, onTextAdded, syncGrade, openInspector}) {
    const value = id => byId(id).value;
    const color = () => value('color');
    const stroke = () => Math.min(150,Math.max(1,Number(value('brushSize')) || 1));
    const active = () => canvas.getActiveObject();
    const pressed = id => byId(id).getAttribute('aria-pressed') === 'true';
    const layers = byId('layers');
    const menu = byId('layerMenu');
    const canvasElement = canvas.upperCanvasEl;
    canvasElement.tabIndex = 0;
    canvasElement.setAttribute('aria-label','Image canvas. Press Shift+F10 for selected layer actions.');
    const groupButton = byId('groupLayers');
    const ungroupButton = byId('ungroup');
    const multiSelect = byId('layerMultiSelect');
    const available = layer => layer.visible && !layer.locked && !layer.excludeFromExport;
    const layerButtons = new Map();
    const tabs = document.querySelectorAll('[data-inspector]');
    const inspectorContent = document.querySelector('.inspectorContent');
    const inkInspector = byId('inkInspector');
    const brushSettings = byId('brushSettings');
    let selectionAnchor, restoreMenuFocus, restoringSelection = false;

    function showInspector(panel) {
        const changed = document.querySelector('[data-inspector][aria-pressed="true"]')?.dataset.inspector !== panel;
        for (const tab of tabs) {
            const visible = tab.dataset.inspector === panel;
            tab.setAttribute('aria-pressed',String(visible));
            byId(tab.getAttribute('aria-controls')).hidden = !visible;
        }
        if (changed) inspectorContent.scrollTop = 0;
    }
    for (const tab of tabs) tab.onclick = () => showInspector(tab.dataset.inspector);

    const toolIcons = {
        selectTool:MousePointer2, crop:Crop, draw:Pencil, rotate:RotateCw, flip:FlipHorizontal2, flipVertical:FlipVertical2,
        raise:ArrowUp, lower:ArrowDown, duplicate:Copy, removeLayer:Trash2, groupLayers:GroupIcon,
        ungroup:Ungroup, bold:Bold, italic:Italic, underline:Underline,
        draftBold:Bold, draftItalic:Italic, draftUnderline:Underline,
    };
    function iconButton(button, title, icon, iconOnly = true) {
        button.title = title;
        button.setAttribute('aria-label',title);
        button.replaceChildren(createElement(icon, {'aria-hidden':'true'}));
        if (!iconOnly) {
            const text = document.createElement('span');
            text.textContent = title;
            button.append(text);
        }
    }
    for (const [id,icon] of Object.entries(toolIcons)) {
        const button = byId(id);
        iconButton(button,button.textContent,icon,!!button.closest('#textInspector, #textComposer'));
    }
    multiSelect.onclick = () => multiSelect.setAttribute('aria-pressed',String(!pressed('layerMultiSelect')));

    function setSelection(objects) {
        canvas.discardActiveObject();
        if (objects.length > 1) canvas.setActiveObject(new ActiveSelection(objects, {canvas}));
        else if (objects.length) canvas.setActiveObject(objects[0]);
        canvas.requestRenderAll();
    }

    function chooseLayer(layer, event) {
        selectMode('select', {keepSidebars:true});
        const selected = canvas.getActiveObjects();
        const toggle = event.metaKey || event.ctrlKey || pressed('layerMultiSelect');
        let selection = [layer];
        if (event.shiftKey) {
            const order = canvas.getObjects();
            const from = order.indexOf(selectionAnchor ?? selected[0]);
            const to = order.indexOf(layer);
            if (from >= 0) selection = order.slice(Math.min(from,to), Math.max(from,to) + 1).filter(available);
            if (toggle) selection = [...new Set([...selected, ...selection])];
        } else {
            selectionAnchor = layer;
            if (toggle) selection = selected.includes(layer) ? selected.filter(item => item !== layer) : [...selected, layer];
        }
        setSelection(selection);
        layerButtons.get(layer)?.focus({preventScroll:true});
    }

    const menuActions = new Map([
        ['properties', {icon:SlidersHorizontal, run() {
            showInspector('properties');
            openInspector();
        }}],
        ['imageDuplicate', {button:byId('duplicate'), icon:Copy}],
        ['imageRaise', {button:byId('raise'), icon:ArrowUp}],
        ['imageLower', {button:byId('lower'), icon:ArrowDown}],
        ['imageGroup', {button:groupButton, icon:GroupIcon}],
        ['imageUngroup', {button:ungroupButton, icon:Ungroup}],
        ['imageDelete', {button:byId('removeLayer'), icon:Trash2}],
    ]);
    for (const option of menu.querySelectorAll('[data-layer-action]')) {
        const {button,icon,run} = menuActions.get(option.dataset.layerAction);
        option.prepend(createElement(icon, {'aria-hidden':'true'}));
        option.onclick = () => {
            menu.hidePopover();
            restoreMenuFocus?.();
            if (run) run();
            else button.click();
        };
    }
    dismissContextMenu(menu);
    menu.onkeydown = event => {
        if (event.key === 'Escape') {
            menu.hidePopover();
            restoreMenuFocus?.();
            return;
        }
        const shortcut = shortcutAction(event, [...menuActions.keys()]);
        if (shortcut) {
            const option = menu.querySelector(`[data-layer-action="${shortcut}"]`);
            event.preventDefault();
            if (!option.hidden) option.click();
        }
    };

    function layerMenu(event, layer, {keyboard = false, fromCanvas = false} = {}) {
        if (layer && !available(layer)) return;
        if (layer && !canvas.getActiveObjects().includes(layer)) {
            selectMode('select', {keepSidebars:true});
            setSelection([layer]);
        }
        if (!canvas.getActiveObjects().length) return;
        event.preventDefault();
        restoreMenuFocus = () => (fromCanvas ? canvasElement : layerButtons.get(layer))?.focus({preventScroll:true});
        for (const option of menu.querySelectorAll('[data-layer-action]')) {
            const id = option.dataset.layerAction;
            const {button} = menuActions.get(id);
            option.hidden = !!(button?.hidden || button?.disabled);
            const keycap = option.querySelector('kbd');
            const key = binding(id);
            keycap.hidden = !key;
            if (key) keycap.textContent = shortcutLabel(key);
        }
        const rect = (fromCanvas ? canvasElement : layerButtons.get(layer)).getBoundingClientRect();
        menu.showPopover();
        menu.style.left = Math.max(0, Math.min(keyboard ? rect.left : event.clientX, innerWidth - menu.offsetWidth - 8)) + 'px';
        menu.style.top = Math.max(0, Math.min(keyboard ? rect.bottom : event.clientY, innerHeight - menu.offsetHeight - 8)) + 'px';
        (menu.querySelector('button:not([hidden])') ?? menu).focus();
    }
    const menuKey = event => event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10');
    canvasElement.addEventListener('keydown', event => {
        if (menuKey(event) && !canvas.skipTargetFind) layerMenu(event, null, {keyboard:true,fromCanvas:true});
    });
    canvas.on('contextmenu', ({e,target}) => {
        if (target) layerMenu(e, target instanceof ActiveSelection ? null : target, {fromCanvas:true});
    });
    function pencil() {
        const brush = new PencilBrush(canvas);
        const marker = value('brush') === 'Highlighter';
        brush.color = color() + (marker ? '66' : '');
        brush.width = stroke() * (marker ? 3 : 1);
        if (value('brush') === 'Dashed') brush.strokeDashArray = [stroke()*2,stroke()*1.5];
        canvas.freeDrawingBrush = brush;
    }
    // Apply paint to the actual objects, not Fabric's temporary selection wrapper.
    function paintTargets(objects = canvas.getActiveObjects()) {
        const targets = [];
        function visit(object) {
            if (!available(object)) return;
            if (object instanceof Group) {
                for (const child of object.getObjects()) visit(child);
            } else if (!(object instanceof FabricImage)) targets.push(object);
        }
        for (const object of objects) visit(object);
        return targets;
    }
    function fillable(object) {
        return !(object instanceof Path || object instanceof Line) || !!object.fill || canFillShape(object);
    }
    function paintChannels(targets) {
        const outlines = targets.filter(object => !(object instanceof IText));
        return {
            inkTargets: outlines.length ? outlines : targets,
            inkProperty: outlines.length ? 'stroke' : 'fill',
            fills: outlines.length ? targets.filter(fillable) : [],
        };
    }
    function preserveSelection(operation) {
        const selected = canvas.getActiveObjects();
        const multiple = active()?.isType('ActiveSelection');
        try { return operation(); }
        finally {
            if (multiple) {
                restoringSelection = true;
                try { setSelection(selected); }
                finally { restoringSelection = false; }
            }
        }
    }
    function commitPaint() {
        const selected = canvas.getActiveObjects();
        const multiple = active()?.isType('ActiveSelection');
        commit();
        // Project serialization clears an ActiveSelection to preserve coordinates.
        if (multiple) setSelection(selected);
    }
    byId('brush').onchange = pencil;
    byId('brushSize').onchange = () => {
        pencil();
        const targets = canvas.isDrawingMode ? [] : paintTargets().filter(object => object.stroke);
        if (targets.length) {
            for (const object of targets) object.set('strokeWidth',stroke());
            commitPaint();
        }
    };
    function applyColor() {
        pencil();
        const {inkTargets,inkProperty} = paintChannels(paintTargets());
        const targets = inkTargets.filter(object => object.get(inkProperty) !== color());
        if (targets.length) {
            for (const object of targets) {
                if (inkProperty === 'stroke' && !object.strokeWidth) object.set('strokeWidth',stroke());
                object.set(inkProperty,color());
                object.setCoords();
            }
            commitPaint();
        }
    }
    function applyFill() {
        let changed = false;
        for (const object of paintChannels(paintTargets()).fills) {
            const alpha = typeof object.fill === 'string' ? new Color(object.fill).getAlpha() || 1 : 1;
            const fill = alpha === 1 ? value('fillColor') : new Color(value('fillColor')).setAlpha(alpha).toRgba();
            if (object.fill === fill) continue;
            object.set('fill',fill);
            changed = true;
        }
        if (changed) commitPaint();
    }
    byId('color').onchange = byId('applyColor').onclick = applyColor;
    byId('fillColor').onchange = byId('applyFill').onclick = applyFill;
    function typography(prefix = '') {
        const field = id => prefix ? prefix + id[0].toUpperCase() + id.slice(1) : id;
        return {fontSize:Math.min(1024,Math.max(1,Number(value(field('textSize'))) || 12)),
            fontFamily:value(field('font')),fontWeight:pressed(field('bold')) ? 'bold' : 'normal',
            fontStyle:pressed(field('italic')) ? 'italic' : 'normal',underline:pressed(field('underline'))};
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
    for (const id of ['draftBold','draftItalic','draftUnderline']) {
        byId(id).onclick = () => byId(id).setAttribute('aria-pressed',String(!pressed(id)));
    }
    byId('font').onchange = byId('textSize').onchange = restyle;
    function caption(watermark) {
        const text = value('caption').trim();
        if (!text) { byId('caption').focus(); return notify('Enter text first.',true); }
        const {width,height} = size();
        const label = new IText(text,{...typography('draft'),fill:value('draftColor'),left:width/2,top:height/2,
            angle:watermark ? -20 : 0,opacity:watermark ? 0.42 : 1,label:watermark ? 'Watermark' : 'Text'});
        label.scale(Math.min(1,width*0.95/label.width,height*0.95/label.height));
        if (add([label])) onTextAdded();
    }
    byId('textComposer').onsubmit = event => {
        event.preventDefault();
        caption(event.submitter?.id === 'watermark');
    };
    function addShape(label, finish = 'outline') {
        const {width,height} = size();
        if (!width || !height) return;
        const w = width*0.45, h = height*0.4;
        const opts = {label,left:width/2,top:height/2,...shapePaint(color(),stroke(),finish,!['Line','Arrow'].includes(label))};
        const head = Math.min(w/3,h/2);
        const arrow = label === 'Arrow' ? ' M ' + (w-head) + ' ' + -head + ' L ' + w + ' 0 L ' + (w-head) + ' ' + head : '';
        const object = label === 'Rectangle' ? new Rect({...opts,width:w,height:h}) :
            label === 'Triangle' ? new Triangle({...opts,width:w,height:h}) :
            label === 'Ellipse' ? new Ellipse({...opts,rx:w/2,ry:h/2}) :
            new Path('M 0 0 L ' + w + ' 0' + arrow,opts);
        add([object]);
    }

    function action(name, icon, click, iconOnly = false) {
        const button = document.createElement('button');
        iconButton(button,name,icon,iconOnly);
        button.onclick = click;
        return button;
    }
    function sync() {
        const selected = canvas.getActiveObjects();
        const object = active();
        const isText = object instanceof IText;
        const drawSettings = canvas.isDrawingMode || !object;
        const targets = paintTargets(selected);
        const strokes = targets.filter(layer => layer.stroke);
        const {inkTargets,inkProperty,fills} = paintChannels(targets);
        const canColor = targets.length > 0;
        const canFilter = object ? object instanceof FabricImage : canvas.getObjects().some(layer => layer instanceof FabricImage);
        const {width,height} = size();
        byId('canvasDimensions').textContent = width ? width + ' × ' + height + ' px' : '';
        byId('selectedLayerTools').hidden = !selected.length;
        byId('noLayerSelected').hidden = !!selected.length;
        byId('layerPropertiesTitle').textContent = selected.length > 1 ? selected.length + ' layers selected' : object?.label || object?.type || 'Layer';
        byId('layerTransform').hidden = byId('opacityControl').hidden = selected.length !== 1;
        byId('layerSizeControl').hidden = selected.length !== 1;
        if (selected.length === 1) {
            const {x,y} = object.getCenterPoint();
            byId('layerX').value = Math.round(x*10)/10;
            byId('layerY').value = Math.round(y*10)/10;
            byId('layerAngle').value = Math.round(object.angle*10)/10;
            byId('layerDimensions').value = Math.round(object.getScaledWidth()) + ' × ' + Math.round(object.getScaledHeight());
        }
        groupButton.disabled = selected.length < 2;
        ungroupButton.disabled = !(object instanceof Group) || object.isType('ActiveSelection');
        if (drawSettings && inkInspector.parentElement !== brushSettings) brushSettings.append(inkInspector);
        if (!drawSettings && inkInspector.parentElement === brushSettings) byId('textInspector').before(inkInspector);
        inkInspector.hidden = !drawSettings && !canColor;
        byId('inkTitle').textContent = drawSettings ? 'Brush' : 'Paint';
        byId('inkColorLabel').textContent = !drawSettings && inkProperty === 'stroke' ? 'Stroke' : 'Color';
        byId('brushTypeControl').hidden = !drawSettings;
        byId('strokeControl').hidden = !drawSettings && !strokes.length;
        byId('fillColorControl').hidden = !fills.length || drawSettings;
        byId('fillStrengthControl').hidden = !fills.length || drawSettings;
        byId('fillStrength').value = typeof fills[0]?.fill === 'string' ? Math.round(new Color(fills[0].fill).getAlpha()*100) : 0;
        byId('fillStrengthValue').value = value('fillStrength') + '%';
        byId('multiPaintActions').hidden = targets.length < 2 || drawSettings;
        byId('applyColor').textContent = inkProperty === 'stroke' ? 'Apply stroke' : 'Apply color';
        byId('applyFill').hidden = !fills.length;
        const mixed = values => new Set(values.map(value => typeof value === 'string' ? '#' + new Color(value).toHex() : '')).size > 1;
        const mixedColor = mixed(inkTargets.map(layer => layer.get(inkProperty)));
        const mixedFill = mixed(fills.map(layer => layer.fill));
        const hint = byId('multiPaintHint');
        hint.hidden = selected.length < 2 && targets.length < 2;
        hint.textContent = (mixedColor || mixedFill ? 'Mixed colors: choose a color or use Apply to match the layers. ' : '')
            + 'Colors apply to compatible selected layers. Images are unchanged.';
        byId('textInspector').hidden = !isText;
        byId('saveTextPreset').hidden = !isText;
        byId('selectedTextControl').hidden = !isText;
        byId('filterControl').hidden = byId('filter').hidden = !canFilter;
        byId('filterHint').hidden = canFilter;
        syncGrade();
        layerButtons.clear();
        layers.replaceChildren();
        for (const layer of canvas.getObjects().reverse()) {
            if (layer.excludeFromExport) continue;
            const row = document.createElement('div');
            const title = (layer.label || layer.type) + (layer.text ? ' · ' + layer.text.slice(0,18) : '');
            const icon = layer instanceof IText ? Type : layer instanceof FabricImage ? Image
                : layer instanceof Group ? GroupIcon : Box;
            const choose = action(title, icon, event => chooseLayer(layer, event));
            choose.disabled = !available(layer);
            choose.classList.toggle('selected',selected.includes(layer));
            choose.setAttribute('aria-pressed', String(selected.includes(layer)));
            choose.onkeydown = event => {
                if (menuKey(event)) layerMenu(event, layer, {keyboard:true});
            };
            layerButtons.set(layer, choose);
            row.oncontextmenu = event => layerMenu(event,layer);
            row.append(choose,action(layer.visible ? 'Hide layer' : 'Show layer',layer.visible ? Eye : EyeOff,() => {
                canvas.discardActiveObject();
                layer.set('visible',!layer.visible);
                commit();
            },true),action(layer.locked ? 'Unlock layer' : 'Lock layer',layer.locked ? Lock : LockOpen,() => {
                canvas.discardActiveObject();
                lock(layer,!layer.locked);
                commit();
            },true));
            layers.append(row);
        }
        byId('layerCount').value = selected.length > 1 ? selected.length + ' selected' : layers.children.length;
        for (const id of ['raise','lower','duplicate','opacity']) byId(id).disabled = selected.length !== 1;
        byId('removeLayer').disabled = !selected.length;
        byId('opacity').value = Math.round((object?.opacity ?? 1)*100);
        byId('opacityValue').value = value('opacity') + '%';
        if (strokes.length) byId('brushSize').value = strokes[0].strokeWidth;
        if (isText) {
            byId('layerText').value = object.text;
            byId('font').value = object.fontFamily;
            byId('textSize').value = object.fontSize;
            byId('bold').setAttribute('aria-pressed',String(object.fontWeight === 'bold' || Number(object.fontWeight) >= 600));
            byId('italic').setAttribute('aria-pressed',String(object.fontStyle === 'italic'));
            byId('underline').setAttribute('aria-pressed',String(!!object.underline));
        }
        const ink = inkTargets[0]?.get(inkProperty);
        if (typeof ink === 'string') byId('color').value = '#' + new Color(ink).toHex();
        if (typeof fills[0]?.fill === 'string') byId('fillColor').value = '#' + new Color(fills[0].fill).toHex();
    }
    for (const event of ['selection:created','selection:updated']) canvas.on(event,() => {
        if (!restoringSelection) showInspector('properties');
        sync();
    });
    canvas.on('selection:cleared',sync);
    byId('opacity').oninput = () => {
        byId('opacityValue').value = value('opacity') + '%';
        active()?.set('opacity',Number(value('opacity'))/100);
        canvas.requestRenderAll();
    };
    byId('opacity').onchange = commit;
    for (const [id,factor] of [['shrinkLayer',1/1.1],['growLayer',1.1]]) {
        byId(id).onclick = () => {
            const object = active();
            if (!object || canvas.getActiveObjects().length !== 1) return;
            const scaleX = object.scaleX * factor;
            const scaleY = object.scaleY * factor;
            if (Math.min(scaleX,scaleY) < .001 || Math.max(scaleX,scaleY) > 1000000) return;
            const center = object.getCenterPoint();
            object.set({scaleX,scaleY});
            object.setPositionByOrigin(center,'center','center');
            object.setCoords();
            commit();
        };
    }
    byId('fillStrength').oninput = () => {
        const strength = Number(value('fillStrength'));
        byId('fillStrengthValue').value = strength + '%';
        for (const layer of paintChannels(paintTargets()).fills) {
            const fill = new Color(typeof layer.fill === 'string' ? layer.fill : value('fillColor'));
            layer.set('fill',fill.setAlpha(strength/100).toRgba());
        }
        canvas.requestRenderAll();
    };
    byId('fillStrength').onchange = commitPaint;
    for (const [id,axis] of [['layerX','x'],['layerY','y'],['layerAngle','angle']]) {
        byId(id).onchange = () => {
            const object = active();
            if (!object || canvas.getActiveObjects().length !== 1) return;
            const number = byId(id).valueAsNumber;
            if (!Number.isFinite(number) || Math.abs(number) > 1000000) return sync();
            const center = object.getCenterPoint();
            if (axis === 'angle') object.rotate(number % 360);
            object.setPositionByOrigin(new Point(axis === 'x' ? number : center.x, axis === 'y' ? number : center.y),'center','center');
            object.setCoords();
            commit();
        };
    }
    byId('layerText').onchange = () => {
        const object = active();
        if (!(object instanceof IText)) return;
        object.set('text',value('layerText'));
        object.setCoords();
        commit();
    };
    byId('raise').onclick = () => { if (canvas.bringObjectForward(active())) commit(); };
    byId('lower').onclick = () => { if (canvas.sendObjectBackwards(active())) commit(); };
    byId('duplicate').onclick = async () => {
        const copy = await active().clone(['label','effects','grade','colorReplacement','locked']);
        copy.set({left:copy.left+5,top:copy.top+5});
        add([copy]);
    };
    byId('removeLayer').onclick = () => {
        const selection = canvas.getActiveObjects();
        canvas.discardActiveObject();
        canvas.remove(...selection);
        commit();
    };
    groupButton.onclick = () => {
        const selected = canvas.getActiveObjects();
        if (selected.length < 2) return;
        if (sceneUsage(canvas.getObjects()).layers >= PROJECT_LAYER_LIMIT || sceneUsage(selected).depth >= PROJECT_GROUP_DEPTH) {
            notify('Grouping would exceed the project layer or nesting limit.',true);
            return;
        }
        const order = canvas.getObjects();
        const parts = order.filter(layer => selected.includes(layer));
        // Insert at the topmost selected slot while preserving the parts' relative order.
        const index = order.indexOf(parts.at(-1)) - parts.length + 1;
        const moveFocus = document.activeElement === groupButton;
        canvas.discardActiveObject();
        canvas.remove(...parts);
        const group = groupAsset(parts,'Group');
        canvas.insertAt(index,group);
        canvas.setActiveObject(group);
        selectionAnchor = group;
        multiSelect.setAttribute('aria-pressed','false');
        commit();
        if (moveFocus) ungroupButton.focus({preventScroll:true});
    };
    ungroupButton.onclick = () => {
        const group = active();
        if (!(group instanceof Group) || group.isType('ActiveSelection')) return;
        const index = canvas.getObjects().indexOf(group);
        const moveFocus = document.activeElement === ungroupButton;
        const opacity = group.opacity;
        canvas.discardActiveObject();
        const parts = group.removeAll();
        canvas.remove(group);
        for (const part of parts) {
            part.set('opacity', part.opacity * opacity);
            part.setCoords();
        }
        canvas.insertAt(index, ...parts);
        selectMode('select', {keepSidebars:true});
        commit();
        const selectable = parts.filter(available);
        selectionAnchor = selectable[0];
        setSelection(selectable);
        if (moveFocus) (groupButton.disabled ? layerButtons.get(selectionAnchor) : groupButton)?.focus({preventScroll:true});
    };
    return {sync,pencil,showInspector,preserveSelection,addShape};
}
