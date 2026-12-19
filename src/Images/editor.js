import { routeUrl } from '../Shared/js/routes.js';
/**
 * Keep a Fabric scene in original image coordinates. Crops move the artboard
 * without cutting away layer data. Only raster exports flatten the scene.
 */
import { preference } from '../Shared/js/preferences.js';
import { matchesShortcut, shortcutAction } from '../Shared/js/keybindings.js';
import { Canvas, FabricImage, Rect, Point, IText, util } from 'fabric';
import { byId, fail, notify, request } from '../Shared/js/api.js';
import { downloadCopy, saveCopy } from '../Shared/js/shared.js';
import { decide } from '../Shared/js/panels.js';
import { enableOptimization } from './optimize.js';
import { raster, readSvg, restoreProject, serialize, applyEffects, lock } from './project.js';
import { enableTools } from './tools.js';
import { setupLibrary } from './library.js';

const id = new URLSearchParams(location.search).get('image');
const directory = id?.includes('/') ? id.slice(0,id.lastIndexOf('/')) : '/';
const fileName = id?.split('/').pop() || 'image';
const base = fileName.replace(/(?:\.fm)?\.[^.]+$/i,'');
const area = byId('canvasArea');
const tools = byId('tools');
const canvas = new Canvas('artboard', {preserveObjectStacking:true, enableRetinaScaling:false});
const mobile = matchMedia('(max-width:760px)');
const undo = [], redo = [];
let width, height, revision, mime, mode, crop, start, saved, current;
let busy = false;
const {sync, pencil} = enableTools(canvas, {commit, selectMode, add, size:() => ({width,height})});
setupLibrary({add, size:() => ({width,height})});

function inspector(visible) {
    tools.hidden = !visible;
    byId('toggleTools').setAttribute('aria-expanded',String(visible));
}
byId('toggleTools').onclick = () => inspector(tools.hidden);
byId('hideTools').onclick = () => inspector(false);
mobile.onchange = () => inspector(!mobile.matches && preference('image.openTools','true') === 'true');
inspector(!mobile.matches && preference('image.openTools','true') === 'true');

let zoomFactor = 1, zoomInitialized = false;
function fit() {
    if (!width || !area.clientWidth) return;
    const zoom = Math.min(area.clientWidth / width, area.clientHeight / height, 2) * zoomFactor;
    if (!zoom) return;
    if (preference('image.zoom','fit') === '100' && !zoomInitialized) {
        zoomFactor = 1 / Math.min(area.clientWidth / width, area.clientHeight / height, 2);
        zoomInitialized = true;
        return fit();
    }
    zoomInitialized = true;
    canvas.setDimensions({width:Math.round(width*zoom), height:Math.round(height*zoom)});
    canvas.setViewportTransform([zoom,0,0,zoom,0,0]);
    byId('zoomLevel').textContent = Math.round(zoom * 100) + '%';
}
new ResizeObserver(fit).observe(area);
byId('zoomIn').onclick = () => { zoomFactor = Math.min(zoomFactor * 1.25, 8); fit(); };
byId('zoomOut').onclick = () => { zoomFactor = Math.max(zoomFactor / 1.25, 0.2); fit(); };
byId('zoomFit').onclick = () => { zoomFactor = 1; fit(); };

function snapshot() {
    const previous = canvas.viewportTransform;
    canvas.setViewportTransform([1,0,0,1,0,0]);
    try { return canvas.toCanvasElement(1,{width,height,filter:object => object !== crop}); }
    finally { canvas.setViewportTransform(previous); }
}

function selectMode(next = 'select') {
    if (crop) canvas.remove(crop);
    crop = start = null;
    mode = next;
    canvas.isDrawingMode = mode === 'draw';
    canvas.selection = mode === 'select';
    canvas.skipTargetFind = !canvas.selection;
    canvas.defaultCursor = mode === 'crop' ? 'crosshair' : 'default';
    if (mode === 'draw') pencil();
    if (mode !== 'select') canvas.discardActiveObject();
    for (const key of ['selectTool','draw','crop']) byId(key).classList.toggle('active', key === (mode === 'select' ? 'selectTool' : mode));
    byId('hint').textContent = mode === 'crop' ? 'Drag a rectangle to crop · Esc to cancel' :
        mode === 'draw' ? 'Drag to draw · Esc to finish' : width + ' × ' + height + ' px · Shift-click to select multiple layers · Double-click text to edit';
    if (mobile.matches) inspector(false);
    canvas.requestRenderAll();
}

function project() {
    // A multi-selection stores temporary relative coordinates on its children.
    const active = canvas.getActiveObject();
    if (active?.type === 'activeselection') canvas.discardActiveObject();
    return {format:'fileMagician-1',width,height,layers:canvas.getObjects().filter(o => o !== crop).map(serialize)};
}
function status() {
    byId('undo').disabled = !undo.length;
    byId('redo').disabled = !redo.length;
    byId('editStatus').textContent = saved === current ? '' : 'Unsaved edits';
    canvas.requestRenderAll();
    sync();
}
function commit() {
    if (busy) return;
    if (current) undo.push(current);
    if (undo.length > 20) undo.shift();
    redo.length = 0;
    current = project();
    status();
}
function install(scene, objects) {
    canvas.discardActiveObject();
    canvas.clear();
    width = scene.width;
    height = scene.height;
    canvas.add(...objects);
    selectMode();
    fit();
}
async function restore(from, to) {
    if (busy || !from.length) return;
    const state = from.at(-1);
    await task(async () => {
        const objects = await restoreProject(state);
        install(state, objects);
        to.push(current);
        current = from.pop();
        status();
    });
}

async function task(work) {
    if (busy) return;
    busy = true;
    document.querySelector('.studioBody').inert = true;
    document.querySelector('.studioBar').inert = true;
    try { await work(); }
    catch (error) { fail(error); }
    finally {
        document.querySelector('.studioBody').inert = false;
        document.querySelector('.studioBar').inert = false;
        busy = false;
    }
}

function add(objects) {
    const all = [...canvas.getObjects(), ...objects];
    if (all.length > 500 || all.reduce((sum,o) => sum + (o instanceof FabricImage ? o.width*o.height : 0),0) > 32000000) {
        notify('Limit of 500 layers or 32 megapixels of images reached.',true);
        return false;
    }
    selectMode();
    canvas.discardActiveObject();
    canvas.add(...objects);
    if (objects.length === 1) canvas.setActiveObject(objects[0]);
    commit();
    return true;
}
canvas.on('object:modified',commit);
canvas.on('path:created',({path}) => {
    path.label = byId('brush').value;
    if (canvas.size() > 500) { canvas.remove(path); notify('Layer limit reached.',true); return; }
    commit();
});

function transform(matrix, w, h) {
    selectMode();
    canvas.discardActiveObject();
    for (const object of canvas.getObjects()) {
        util.addTransformToObject(object,matrix);
        object.setCoords();
    }
    width = w;
    height = h;
    fit();
    selectMode();
    commit();
}

byId('selectTool').onclick = () => selectMode();
byId('rotate').onclick = () => transform([0,1,-1,0,height,0],height,width);
byId('flip').onclick = () => transform([-1,0,0,1,width,0],width,height);
byId('flipVertical').onclick = () => transform([1,0,0,-1,0,height],width,height);
byId('undo').onclick = () => restore(undo,redo);
byId('redo').onclick = () => restore(redo,undo);
byId('crop').onclick = () => selectMode(mode === 'crop' ? 'select' : 'crop');
byId('draw').onclick = () => selectMode(mode === 'draw' ? 'select' : 'draw');

function bounded(point) {
    return new Point(Math.round(Math.max(0,Math.min(point.x,width))), Math.round(Math.max(0,Math.min(point.y,height))));
}
canvas.on('mouse:down',({scenePoint}) => {
    if (mode !== 'crop') return;
    start = bounded(scenePoint);
    crop = new Rect({left:start.x,top:start.y,originX:'left',originY:'top',width:0,height:0,
        fill:'#519eff55',stroke:'white',strokeDashArray:[4,3],evented:false,selectable:false,excludeFromExport:true});
    canvas.add(crop);
});
canvas.on('mouse:move',({scenePoint}) => {
    if (!crop) return;
    const p = bounded(scenePoint);
    crop.set({left:Math.min(start.x,p.x),top:Math.min(start.y,p.y),width:Math.abs(p.x-start.x),height:Math.abs(p.y-start.y)});
    canvas.requestRenderAll();
});
canvas.on('mouse:up',() => {
    if (!crop) return;
    const {left,top,width:w,height:h} = crop;
    if (w >= 2 && h >= 2) transform([1,0,0,1,-left,-top],w,h);
    else selectMode();
});

byId('filter').onchange = event => {
    const name = event.target.value;
    event.target.value = '';
    if (!name) return;
    const active = canvas.getActiveObject();
    const target = active instanceof FabricImage ? active : canvas.getObjects().find(o => o instanceof FabricImage);
    if (!target) return notify('Select a raster image first.',true);
    const names = name === 'Reset' ? [] : [...(target.effects || []),name];
    if (names.length > 12) return notify('Reset filters before adding more.',true);
    applyEffects(target,names);
    commit();
};

document.addEventListener('keydown', event => {
    if (busy || event.defaultPrevented || event.target.closest('.drawer, [role="dialog"], :popover-open')) return;
    const editing = canvas.getActiveObject();
    if (editing?.isEditing) {
        if (!(event.ctrlKey || event.metaKey || event.altKey) || !matchesShortcut(event, 'imageSave')) return;
        event.preventDefault(); event.stopPropagation();
        editing.exitEditing();
        byId('saveImage').click();
        return;
    }
    const typing = !!event.target.closest('input,select,textarea,[contenteditable]:not([contenteditable="false"])');
    if (!typing && event.key === 'Escape') selectMode();
    const actions = {
        imageUndo:'undo', imageRedo:'redo', imageDelete:'removeLayer', imageSave:'saveImage',
        imageDownload:'download', imageSelect:'selectTool', imageCrop:'crop', imageDraw:'draw',
        imageRotate:'rotate', imageFlipHorizontal:'flip', imageFlipVertical:'flipVertical',
        imageZoomIn:'zoomIn', imageZoomOut:'zoomOut', imageZoomFit:'zoomFit',
        imageDuplicate:'duplicate', imageRaise:'raise', imageLower:'lower', imageTools:'toggleTools',
        imageText:'addText', imageWatermark:'watermark', imageOptimize:'optimize', imageSaveProject:'saveProject',
        imageRectangle:'[data-shape="Rectangle"]', imageEllipse:'[data-shape="Ellipse"]',
        imageTriangle:'[data-shape="Triangle"]', imageLine:'[data-shape="Line"]', imageArrow:'[data-shape="Arrow"]',
    };
    const eligible = Object.keys(actions).filter(key => !typing || (key === 'imageSave' && (event.ctrlKey || event.metaKey || event.altKey)));
    const id = shortcutAction(event, eligible);
    if (!id) return;
    event.preventDefault(); event.stopPropagation();
    const target = actions[id].startsWith('[') ? document.querySelector(actions[id]) : byId(actions[id]);
    target?.click();
}, true);

function projectBlob() {
    return new Blob([JSON.stringify(project())],{type:'application/json'});
}
byId('downloadProject').onclick = () => downloadCopy(base + '.fm.json',projectBlob());
byId('saveProject').onclick = () => task(async () => {
    const blob = projectBlob();
    if (blob.size > 16777216) throw new Error('Project exceeds 16 MiB. Download a local project instead.');
    const name = await saveCopy(directory,base + '.fm.json',blob);
    saved = current;
    status();
    notify('Saved ' + name);
});
byId('download').onclick = () => snapshot().toBlob(blob => downloadCopy(base + '.png',blob));
byId('exportSvg').onclick = () => {
    const svg = canvas.toSVG({suppressPreamble:true,width:String(width),height:String(height),viewBox:{x:0,y:0,width,height}});
    downloadCopy(base + '.svg',new Blob([svg],{type:'image/svg+xml'}));
};

byId('saveImage').onclick = () => task(async () => {
    const img = snapshot().toDataURL(mime,0.95);
    const result = await request(routeUrl('files', {operation:'save_image'}),{id,img,revision});
    revision = result.revision;
    saved = current;
    status();
    notify('Image saved.');
});

function fileAction(button, field, handle) {
    const input = byId(field);
    byId(button).onclick = () => input.click();
    input.onchange = async () => {
        const file = input.files[0];
        input.value = '';
        if (!file) return;
        if (file.size > (field === 'projectFile' ? 64 : 16)*1024*1024) return notify('File exceeds import limit.',true);
        try { await handle(file); } catch (error) { fail(error); }
    };
}
fileAction('overlay','overlayFile', async file => {
    if (!['image/png','image/jpeg','image/webp'].includes(file.type)) throw new Error('Choose a PNG, JPEG or WebP image.');
    const url = URL.createObjectURL(file);
    try {
        const object = await raster(url);
        object.label = 'Overlay';
        object.scale(Math.min(width/object.width,height/object.height)*0.55);
        object.set({left:width/2,top:height/2});
        add([object]);
    } finally { URL.revokeObjectURL(url); }
});
fileAction('importSvg','svgFile',async file => {
    const svg = await readSvg(await file.text());
    const scale = Math.min(width/svg.width,height/svg.height)*0.8;
    const matrix = [scale,0,0,scale,(width-svg.width*scale)/2,(height-svg.height*scale)/2];
    for (const layer of svg.objects) util.addTransformToObject(layer,matrix);
    add(svg.objects);
});
fileAction('loadProject','projectFile',async file => {
    const scene = JSON.parse(await file.text());
    const objects = await restoreProject(scene);
    if (!await decide('Replace the current canvas with this project?', 'Open project',byId('loadProject'))) return;
    install(scene,objects);
    commit();
    // An imported project must not overwrite the image used to launch the editor.
    byId('saveImage').disabled = true;
    byId('imageName').textContent = file.name;
});

try {
    const data = await request(routeUrl('files', {operation:'get_content', id}));
    mime = data.info?.mime;
    revision = data.info?.revision;
    if (data.type === 'svg' || /\.fm\.json$/i.test(fileName)) {
        const source = new TextDecoder().decode(Uint8Array.from(atob(data.content),c=>c.charCodeAt(0)));
        if (data.type === 'svg') {
            const svg = await readSvg(source);
            install(svg,svg.objects);
        } else {
            const scene = JSON.parse(source);
            install(scene,await restoreProject(scene));
        }
    } else {
        if (!mime) throw new Error('Select a valid image.');
        const image = await raster(data.content);
        image.set({left:image.width/2,top:image.height/2,label:'Original'});
        lock(image,true);
        install(image,[image]);
    }
    byId('textSize').value = Math.min(180,Math.max(10,Math.round(height/12)));
    commit();
    saved = current;
    status();
    enableOptimization(id,data.info.sizeByte,snapshot);
    byId('imageName').textContent = id;
    tools.disabled = false;
    byId('download').disabled = false;
    byId('saveImage').disabled = !['image/jpeg','image/png','image/webp'].includes(mime);
    if (byId('saveImage').disabled) notify('Save a project copy or export an image.', 'info');
} catch (error) {
    byId('hint').textContent = 'Image unavailable.';
    fail(error);
}
