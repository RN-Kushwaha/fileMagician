import { imageItemFromUrl, routeUrl } from '../Shared/js/routes.js';
/**
 * Keep a Fabric scene in original image coordinates. Crops move the artboard
 * without cutting away layer data. Only raster exports flatten the scene.
 */
import { preference } from '../Shared/js/preferences.js';
import { matchesShortcut, shortcutAction } from '../Shared/js/keybindings.js';
import { createIcons, UserRound, ExternalLink, FolderPlus, ImagePlus, LogOut, Pipette, Plus, X, Layers2, SlidersHorizontal,
    Scaling, Wrench, Download, Type, Shapes, Stamp, LayoutTemplate, FileCode, ImageDown } from 'lucide';
import { Canvas, InteractiveFabricObject, Rect, Point, IText, util } from 'fabric';
import { byId, fail, notify, request, setStatusDetails, statusSeparator } from '../Shared/js/api.js';
import { closeProfile, startProfile } from '../Auth/profile.js';
import { startSettingsDrawer } from '../Shared/js/systemView.js';
import { startSidebarResize } from '../Shared/js/sidebarResize.js';
import '../Terminal/hosting.js';
import { downloadCopy, saveCopy } from '../Shared/js/shared.js';
import { decide } from '../Shared/js/panels.js';
import { enableOptimization } from './optimize.js';
import { dimensions, raster, readSvg, restoreProject, serialize, applyEffects, lock, groupAsset, sceneUsage, PROJECT_LAYER_LIMIT } from './project.js';
import { rasterTarget } from './grade.js';
import { setupGradePanel } from './gradePanel.js';
import { setupReplaceColorPanel } from './replaceColorPanel.js';
import { enableTools } from './tools.js';
import { setupLibrary } from './library.js';
import { capturePreset } from './customPresets.js';

const id = imageItemFromUrl();
const directory = id?.includes('/') ? id.slice(0,id.lastIndexOf('/')) : '/';
const fileName = id?.split('/').pop() || 'image';
const base = fileName.replace(/(?:\.fm)?\.[^.]+$/i,'');
const area = byId('canvasArea');
const tools = byId('tools');
const inspector = byId('inspector');
const toolToggle = byId('toggleExplorer');
const inspectorToggle = byId('toggleInspector');
// These controls use CSS-pixel sizes. Fabric scales the backing canvases for the display.
Object.assign(InteractiveFabricObject.ownDefaults, {
    cornerSize: 8,
    touchCornerSize: 24,
    cornerStyle: 'rect',
    transparentCorners: false,
    cornerColor: '#ffffff',
    cornerStrokeColor: '#2863cc',
    borderColor: '#3979ef',
    borderScaleFactor: 1,
    padding: 2,
});
const canvas = new Canvas('artboard', {preserveObjectStacking:true});
const mobile = matchMedia('(max-width:760px)');
const undo = [], redo = [];
let width, height, revision, mime, mode, crop, start, saved, current;
let busy = false;
const libraryAddButton = byId('libraryAdd');
const libraryAddMenu = byId('libraryAddMenu');
const textComposer = byId('textComposer');
const syncGrade = setupGradePanel(canvas,commit);
let reopenInspectorAfterPick = false;
const colorReplacement = setupReplaceColorPanel(canvas, {
    commit,
    onPick(picking) {
        if (picking) {
            reopenInspectorAfterPick = mobile.matches && !inspector.hidden;
            if (reopenInspectorAfterPick) setSidebar(inspector,inspectorToggle,false);
        } else if (reopenInspectorAfterPick) {
            reopenInspectorAfterPick = false;
            setSidebar(inspector,inspectorToggle,true);
        }
    },
});
const {sync, pencil, showInspector, preserveSelection, addShape} = enableTools(canvas, {
    commit, selectMode, add, size:() => ({width,height}),
    openInspector() {
        if (inspector.hidden) inspectorToggle.click();
        document.querySelector('[data-inspector="properties"]').focus({preventScroll:true});
    },
    syncGrade() {
        syncGrade();
        colorReplacement.sync();
    },
    onTextAdded() {
        byId('caption').value = '';
        closeTextComposer(true);
    },
});
const {importIcon, addPreset} = setupLibrary({add, addShape, size:() => ({width,height}), onCategory:setLibraryCategory});
createIcons({icons:{UserRound, ExternalLink, FolderPlus, ImagePlus, LogOut, Pipette, Plus, X, Layers2, SlidersHorizontal,
    Scaling, Wrench, Download, Type, Shapes, Stamp, LayoutTemplate, FileCode, ImageDown}});
startProfile();
startSettingsDrawer();
startSidebarResize(tools);

const presetForm = byId('libraryPresetForm');
const inspectorPresetParent = presetForm.parentElement;
const presetName = byId('libraryPresetName');
let pendingPreset;
function closePresetForm() {
    const trigger = pendingPreset?.trigger;
    presetForm.hidden = true;
    pendingPreset = undefined;
    trigger?.focus({preventScroll:true});
}
function openPresetForm(type, trigger) {
    const selection = new Set(canvas.getActiveObjects());
    const objects = canvas.getObjects().filter(object => selection.has(object));
    try {
        const prepare = capturePreset(objects,{width,height},type);
        if (type === 'text') {
            if (tools.hidden) toolToggle.click();
            closeTextComposer();
            textComposer.after(presetForm);
        } else {
            showInspector('properties');
            if (inspector.hidden) inspectorToggle.click();
            inspectorPresetParent.append(presetForm);
        }
        const fallback = type === 'text' ? libraryAddButton : byId('saveComponentPreset');
        pendingPreset = {prepare,type,trigger:trigger.getClientRects().length ? trigger : fallback};
        byId('libraryPresetTitle').textContent = type === 'text' ? 'Save text style' : 'Save component';
        presetName.value = objects.length === 1 ? objects[0].label || '' : '';
        presetForm.hidden = false;
        presetName.focus();
        presetName.select();
    } catch (error) { fail(error); }
}
for (const [id,type] of [['saveTextPreset','text'],['saveComponentPreset','components']]) {
    const trigger = byId(id);
    trigger.onclick = () => openPresetForm(type,trigger);
}
byId('cancelLibraryPreset').onclick = closePresetForm;
presetForm.onkeydown = event => {
    if (event.key === 'Escape') {
        event.stopPropagation();
        closePresetForm();
    }
};
presetForm.onsubmit = async event => {
    event.preventDefault();
    if (!pendingPreset) return;
    const name = presetName.value.trim();
    if (!name) {
        presetName.focus();
        return notify('Enter a preset name.',true);
    }
    const {prepare,type} = pendingPreset;
    let savedPreset = false;
    await task(async () => {
        await addPreset(name,type,await prepare());
        savedPreset = true;
    });
    if (savedPreset) closePresetForm();
    else if (!presetForm.hidden) presetName.focus();
};

const logout = byId('logoutForm');
let confirmedLogout = false;
logout.onsubmit = async event => {
    if (confirmedLogout || !document.body.hasAttribute('data-unsaved')) return;
    event.preventDefault();
    if (await decide('Discard unsaved image edits and sign out?', 'Sign out', closeProfile())) {
        confirmedLogout = true;
        logout.requestSubmit();
    }
};

function setSidebar(panel, toggle, visible) {
    if (panel === tools && !visible) libraryAddMenu.hidePopover();
    panel.hidden = !visible;
    toggle.setAttribute('aria-expanded',String(visible));
}
function bindSidebar(panel, toggle, close, other, otherToggle) {
    toggle.onclick = () => {
        const opening = panel.hidden;
        if (opening && mobile.matches) setSidebar(other, otherToggle, false);
        setSidebar(panel, toggle, opening);
    };
    close.onclick = () => {
        setSidebar(panel, toggle, false);
        toggle.focus();
    };
}
bindSidebar(tools, toolToggle, byId('hideTools'), inspector, inspectorToggle);
bindSidebar(inspector, inspectorToggle, byId('hideInspector'), tools, toolToggle);
function resetSidebars() {
    const visible = !mobile.matches && preference('image.openTools','true') === 'true';
    setSidebar(tools, toolToggle, visible);
    setSidebar(inspector, inspectorToggle, visible);
}
mobile.onchange = resetSidebars;
resetSidebars();

function closeTextComposer(restoreFocus = false) {
    textComposer.hidden = true;
    if (libraryCategory === 'text') libraryAddButton.setAttribute('aria-expanded','false');
    if (restoreFocus && !tools.hidden) libraryAddButton.focus({preventScroll:true});
}
function openTextComposer() {
    if (tools.hidden) toolToggle.click();
    if (libraryCategory !== 'text') document.querySelector('[data-library="text"]').click();
    textComposer.hidden = false;
    libraryAddButton.setAttribute('aria-expanded','true');
    byId('caption').focus();
}
byId('createText').onclick = openTextComposer;
for (const button of inspector.querySelectorAll('[data-browse-assets]')) {
    button.onclick = () => {
        if (tools.hidden) toolToggle.click();
        const category = tools.querySelector(`[data-library="${button.dataset.browseAssets}"]`);
        category.click();
        category.focus();
    };
}
for (const button of inspector.querySelectorAll('[data-library-file]')) {
    button.onclick = () => byId(button.dataset.libraryFile).click();
}
function textShortcut(id) {
    if (textComposer.hidden || tools.hidden) openTextComposer();
    else textComposer.requestSubmit(byId(id));
}
byId('cancelTextComposer').onclick = () => closeTextComposer(true);
textComposer.onkeydown = event => {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    closeTextComposer(true);
};
const libraryActions = {
    shapes:{label:'Add SVG shape', run:() => byId('svgFile').click()},
    icons:{label:'Add icon or image', popover:true},
    text:{label:'Add text', run:() => {
        if (textComposer.hidden) openTextComposer();
        else closeTextComposer(true);
    }},
    components:{label:'Save selection as component', run:() => openPresetForm('components',libraryAddButton)},
};
let libraryCategory = 'shapes';
function setLibraryCategory(category) {
    libraryCategory = category;
    closeTextComposer();
    if (category === 'text') libraryAddButton.setAttribute('aria-controls','textComposer');
    else {
        libraryAddButton.removeAttribute('aria-controls');
        libraryAddButton.removeAttribute('aria-expanded');
    }
    const {label,popover} = libraryActions[category];
    libraryAddMenu.hidePopover();
    libraryAddButton.setAttribute('aria-label',label);
    libraryAddButton.title = label;
    if (popover) libraryAddButton.setAttribute('popovertarget','libraryAddMenu');
    else libraryAddButton.removeAttribute('popovertarget');
}
libraryAddButton.onclick = () => libraryActions[libraryCategory].run?.();
libraryAddMenu.addEventListener('beforetoggle', event => {
    if (event.newState !== 'open') return;
    const anchor = libraryAddButton.getBoundingClientRect();
    const width = Math.min(200,innerWidth - 16);
    libraryAddMenu.style.top = anchor.bottom + 4 + 'px';
    libraryAddMenu.style.left = Math.max(8,anchor.right - width) + 'px';
});
libraryAddMenu.onclick = event => {
    const field = event.target.closest('[data-library-file]')?.dataset.libraryFile;
    if (!field) return;
    libraryAddMenu.hidePopover();
    byId(field).click();
};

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

function imageStatus(text) {
    setStatusDetails(text);
}

function selectMode(next = 'select', {keepSidebars = false} = {}) {
    colorReplacement.stopPicking();
    const brushChanged = (mode === 'draw') !== (next === 'draw');
    if (crop) canvas.remove(crop);
    crop = start = null;
    mode = next;
    canvas.isDrawingMode = mode === 'draw';
    canvas.selection = mode === 'select';
    canvas.skipTargetFind = !canvas.selection;
    canvas.defaultCursor = mode === 'crop' ? 'crosshair' : 'default';
    if (mode === 'draw') {
        pencil();
        showInspector('tools');
    }
    if (mode !== 'select') canvas.discardActiveObject();
    for (const key of ['selectTool','draw','crop']) {
        const selected = key === (mode === 'select' ? 'selectTool' : mode);
        byId(key).classList.toggle('active',selected);
        byId(key).setAttribute('aria-pressed',String(selected));
    }
    const hint = mode === 'crop' ? 'Drag to crop' + statusSeparator + 'Esc to cancel' : mode === 'draw' ? 'Drag to draw' + statusSeparator + 'Esc to finish'
        : 'Shift-click to select layers' + statusSeparator + 'Double-click text to edit';
    imageStatus(width + ' × ' + height + ' px' + statusSeparator + hint);
    if (mobile.matches && !keepSidebars) {
        setSidebar(tools, toolToggle, false);
        setSidebar(inspector, inspectorToggle, false);
    }
    if (brushChanged) sync();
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
    const unsaved = saved !== current;
    document.body.toggleAttribute('data-unsaved', unsaved);
    byId('editStatus').textContent = unsaved ? 'Unsaved edits' : '';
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
    syncCanvasSize();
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
    byId('zoomControls').inert = true;
    try { await work(); }
    catch (error) { fail(error); }
    finally {
        document.querySelector('.studioBody').inert = false;
        document.querySelector('.studioBar').inert = false;
        byId('zoomControls').inert = false;
        busy = false;
    }
}

function add(objects) {
    const {layers,pixels} = sceneUsage([...canvas.getObjects().filter(object => object !== crop), ...objects]);
    if (layers > PROJECT_LAYER_LIMIT || pixels > 32000000) {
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
    if (sceneUsage(canvas.getObjects()).layers > PROJECT_LAYER_LIMIT) { canvas.remove(path); notify('Layer limit reached.',true); return; }
    commit();
});

function transform(matrix, w, h) {
    selectMode('select', {keepSidebars:true});
    canvas.discardActiveObject();
    for (const object of canvas.getObjects()) {
        util.addTransformToObject(object,matrix);
        object.setCoords();
    }
    width = w;
    height = h;
    syncCanvasSize();
    fit();
    selectMode('select', {keepSidebars:true});
    commit();
}

const canvasWidth = byId('canvasWidth');
const canvasHeight = byId('canvasHeight');
const canvasAspect = byId('canvasAspect');
function syncCanvasSize() {
    canvasWidth.value = width;
    canvasHeight.value = height;
}
function linkCanvasSize(input, other, ratio) {
    if (canvasAspect.checked && input.validity.valid) {
        other.value = Math.max(1,Math.round(input.valueAsNumber * ratio));
    }
}
canvasWidth.oninput = () => linkCanvasSize(canvasWidth,canvasHeight,height/width);
canvasHeight.oninput = () => linkCanvasSize(canvasHeight,canvasWidth,width/height);
canvasAspect.onchange = () => linkCanvasSize(canvasWidth,canvasHeight,height/width);
byId('canvasResize').onsubmit = event => {
    event.preventDefault();
    const w = canvasWidth.valueAsNumber;
    const h = canvasHeight.valueAsNumber;
    if (w === width && h === height) return;
    try { dimensions(w,h); }
    catch (error) { return fail(error); }
    transform([w/width,0,0,h/height,0,0],w,h);
};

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
    const target = rasterTarget(canvas);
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
    if (event.key === 'Escape' && event.target.closest('#textComposer')) return;
    if (!typing && event.key === 'Escape') selectMode();
    const actions = {
        imageUndo:'undo', imageRedo:'redo', imageDelete:'removeLayer', imageSave:'saveImage',
        imageDownload:'download', imageSelect:'selectTool', imageCrop:'crop', imageDraw:'draw',
        imageRotate:'rotate', imageFlipHorizontal:'flip', imageFlipVertical:'flipVertical',
        imageZoomIn:'zoomIn', imageZoomOut:'zoomOut', imageZoomFit:'zoomFit',
        imageDuplicate:'duplicate', imageRaise:'raise', imageLower:'lower', imageTools:'toggleExplorer',
        imageGroup:'groupLayers', imageUngroup:'ungroup',
        imageText:() => textShortcut('addText'), imageWatermark:() => textShortcut('watermark'),
        imageOptimize:'optimize', imageSaveProject:'saveProject',
        imageRectangle:() => addShape('Rectangle'), imageEllipse:() => addShape('Ellipse'),
        imageTriangle:() => addShape('Triangle'), imageLine:() => addShape('Line'), imageArrow:() => addShape('Arrow'),
    };
    const eligible = Object.keys(actions).filter(key => !typing || (key === 'imageSave' && (event.ctrlKey || event.metaKey || event.altKey)));
    const id = shortcutAction(event, eligible);
    if (!id) return;
    event.preventDefault(); event.stopPropagation();
    const action = actions[id];
    if (typeof action === 'function') action();
    else byId(action)?.click();
}, true);

function projectBlob() {
    return new Blob([JSON.stringify(preserveSelection(project))],{type:'application/json'});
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

function fileAction(field, handle) {
    const input = byId(field);
    input.onchange = async () => {
        const file = input.files[0];
        input.value = '';
        if (!file) return;
        if (file.size > (field === 'projectFile' ? 64 : 16)*1024*1024) return notify('File exceeds import limit.',true);
        try { await handle(file); } catch (error) { fail(error); }
    };
}
fileAction('overlayFile', async file => {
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
fileAction('svgFile',async file => {
    const svg = await readSvg(await file.text());
    const scale = Math.min(width/svg.width,height/svg.height)*0.8;
    const matrix = [scale,0,0,scale,(width-svg.width*scale)/2,(height-svg.height*scale)/2];
    for (const layer of svg.objects) util.addTransformToObject(layer,matrix);
    add([groupAsset(svg.objects,'SVG artwork')]);
});
fileAction('libraryIconFile',importIcon);
byId('loadProject').onclick = () => byId('projectFile').click();
fileAction('projectFile',async file => {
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
            install(svg,[groupAsset(svg.objects,'SVG artwork')]);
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
    byId('textSize').value = byId('draftTextSize').value = Math.min(180,Math.max(10,Math.round(height/12)));
    commit();
    saved = current;
    status();
    enableOptimization(id,data.info.sizeByte,snapshot);
    byId('imageName').textContent = id;
    tools.disabled = false;
    inspector.disabled = false;
    byId('download').disabled = false;
    byId('saveImage').disabled = !['image/jpeg','image/png','image/webp'].includes(mime);
    if (byId('saveImage').disabled) notify('Save a project copy or export an image.', 'info');
} catch (error) {
    imageStatus('Image unavailable.');
    fail(error);
}
